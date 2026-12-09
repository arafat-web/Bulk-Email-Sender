<?php

namespace App\Jobs;

use App\Mail\SendMail;
use App\Models\CampaignRecipient;
use App\Models\EmailAccount;
use App\Models\EmailContact;
use App\Models\EmailKeyword;
use App\Models\OneTimeSender;
use App\Services\DeliveryTracker;
use App\Services\EmailTrackingInjector;
use App\Services\EmailVerifier;
use App\Services\SendingThrottleService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $email;

    protected $mailData;

    protected $recipientData;

    // Job retry settings
    public $tries = 10;

    public $maxExceptions = 3;

    public $backoff = [60, 300, 900]; // 1 min, 5 min, 15 min

    public $timeout = 120; // 2 minutes timeout

    /**
     * Long window (7 days) so multi-day daily-cap campaigns drain without expiring.
     */
    public function retryUntil(): \DateTime
    {
        return now()->addDays(7)->toDateTime();
    }

    /**
     * Same `smtp-account` limiter as SendIndividualEmailJob: 6/min per
     * account. Without this, instant campaigns bypass throttling entirely.
     */
    public function middleware(): array
    {
        return [new RateLimited('smtp-account')];
    }

    /**
     * Account id for the `smtp-account` rate limiter.
     */
    public function getEmailAccountId(): string|int|null
    {
        try {
            return $this->mailData['email_account_id'] ?? 'default';
        } catch (\Throwable $t) {
            return 'default';
        }
    }

    public function __construct($email, $mailData, $recipientData = null)
    {
        $this->email = $email;
        $this->mailData = $mailData;
        $this->recipientData = $recipientData;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        try {
            // Multi-layer validation (RFC syntax, disposable, DNS/MX)
            $verification = app(EmailVerifier::class)->verify((string) $this->email, checkDns: true, checkSmtp: false);
            if (! $verification['valid']) {
                Log::warning('Invalid email address skipped in job: '.$this->email, ['reason' => $verification['reason']]);
                $this->updateCampaignStats('skipped', $verification['reason'] ?? 'Invalid email address');

                return;
            }

            // Skip unsubscribed recipients (global suppression list + contact status)
            if (\App\Models\EmailUnsubscribe::isUnsubscribed($this->email)) {
                Log::info('Skipped unsubscribed recipient: '.$this->email);
                $this->updateCampaignStats('skipped', 'Unsubscribed');

                return;
            }

            // Get the email account to use
            $emailAccount = null;

            if (isset($this->mailData['email_account_id'])) {
                $emailAccount = EmailAccount::find($this->mailData['email_account_id']);
            }

            if (! $emailAccount) {
                $emailAccount = EmailAccount::getDefault();
            }

            if (! $emailAccount || ! $emailAccount->is_active) {
                throw new Exception('No active email account available for sending emails.');
            }

            // Enforce per-inbox daily sending cap (including active warmup ramp-up cap)
            $throttle = app(SendingThrottleService::class);
            if (! $throttle->hasRemainingDailyQuota($emailAccount)) {
                if ($this->job && config('queue.default') !== 'sync') {
                    $this->release($throttle->secondsUntilNextDailyWindow());

                    return;
                }
                Log::info('Daily sending cap reached for account; skipping in sync mode', [
                    'account_id' => $emailAccount->id,
                    'email' => $this->email,
                ]);
                $this->updateCampaignStats('skipped', 'Daily sending limit reached for '.$emailAccount->email);

                return;
            }

            // Configure mail settings dynamically for this job
            // Note: smtp_password is already decrypted by the model accessor
            Config::set('mail.mailers.smtp.host', $emailAccount->smtp_host);
            Config::set('mail.mailers.smtp.port', $emailAccount->smtp_port);
            Config::set('mail.mailers.smtp.username', $emailAccount->smtp_username);
            Config::set('mail.mailers.smtp.password', $emailAccount->smtp_password);
            Config::set('mail.mailers.smtp.encryption', $emailAccount->smtp_encryption === 'none' ? null : $emailAccount->smtp_encryption);
            Config::set('mail.from.address', $emailAccount->email);
            Config::set('mail.from.name', $emailAccount->from_name);

            // Additional SMTP settings for better delivery
            Config::set('mail.mailers.smtp.timeout', (int) config('email_sender.mail_timeout', 30));
            Config::set('mail.mailers.smtp.local_domain', config('mail.mailers.smtp.local_domain'));

            // Purge the mail manager to ensure fresh configuration
            app('mail.manager')->purge('smtp');

            // Personalize subject/body with admin-defined dynamic keywords (e.g. [company_name], [name])
            $personalizedMailData = $this->personalizeMailData();

            // Inject open pixel + wrap outbound links for click tracking
            $tracked = app(EmailTrackingInjector::class)->prepare(
                (string) ($personalizedMailData['body'] ?? ''),
                isset($personalizedMailData['campaign_id']) ? (int) $personalizedMailData['campaign_id'] : null,
                (string) $this->email
            );
            $personalizedMailData['body'] = $tracked['body'];

            // Send the email and capture SMTP acceptance proof (Message-ID + 250 response)
            $sentMessage = Mail::to($this->email)->send(new SendMail($personalizedMailData, $this->email, $tracked['pixel_url']));
            $proof = DeliveryTracker::extractDeliveryProof($sentMessage);

            // Update contact last_emailed_at if contact exists
            EmailContact::where('email', $this->email)
                ->update(['last_emailed_at' => now()]);

            // Increment emails_sent + sent_today counters atomically
            $throttle->recordSent($emailAccount, 1);

            // Track sent in campaign
            $this->updateCampaignStats('sent', null, $proof);

            // Log successful send (only for debugging if needed)
            if (config('app.debug')) {
                Log::info('Email sent successfully', [
                    'to' => $this->email,
                    'subject' => $personalizedMailData['subject'] ?? $this->mailData['subject'] ?? 'No subject',
                    'account' => $emailAccount->name,
                ]);
            }

        } catch (Exception $e) {
            // Log the error with context
            Log::error('Failed to send email', [
                'to' => $this->email,
                'subject' => $this->mailData['subject'] ?? 'No subject',
                'attempt' => $this->attempts(),
                'error' => $e->getMessage(),
                'account_id' => $this->mailData['email_account_id'] ?? null,
            ]);

            // Bump per-recipient attempt counter so the tracker shows retries.
            $this->touchRecipientAttempt($e->getMessage());

            if (DeliveryTracker::isRecipientHardBounce($e->getMessage())) {
                DeliveryTracker::markContactBounced((string) $this->email);
                $this->updateCampaignStats('bounced', $e->getMessage());

                return; // Permanent recipient rejection — don't retry
            }

            // Count a failure only on the final attempt (retries don't double-count).
            $isFinalAttempt = false;
            try {
                $isFinalAttempt = $this->attempts() >= $this->tries;
            } catch (\Throwable $t) {
                $isFinalAttempt = true;
            }
            if ($isFinalAttempt) {
                // failed() hook also fires — guard there via status check.
                $this->updateCampaignStats('failed', $e->getMessage());
            }

            // Re-throw the exception to trigger retry logic
            throw $e;
        }
    }

    /**
     * Handle a job failure.
     */
    public function failed(Exception $exception): void
    {
        Log::error('Email job finally failed after all retries', [
            'to' => $this->email,
            'subject' => $this->mailData['subject'] ?? 'No subject',
            'error' => $exception->getMessage(),
            'attempts' => $this->attempts(),
        ]);

        // Guard against double counting: handle() already counts the final
        // attempt failure before re-throwing, so only count here if the
        // recipient row is not already marked failed.
        try {
            $campaignId = $this->mailData['campaign_id'] ?? null;
            if ($campaignId) {
                $existing = CampaignRecipient::where('campaign_id', $campaignId)
                    ->where('email', strtolower(trim($this->email)))
                    ->first();
                if (! $existing || ! in_array($existing->status, [CampaignRecipient::STATUS_FAILED, CampaignRecipient::STATUS_BOUNCED], true)) {
                    $outcome = DeliveryTracker::isRecipientHardBounce($exception->getMessage()) ? 'bounced' : 'failed';
                    if ($outcome === 'bounced') {
                        DeliveryTracker::markContactBounced((string) $this->email);
                    }
                    $this->updateCampaignStats($outcome, $exception->getMessage());
                } else {
                    $this->touchRecipientAttempt($exception->getMessage());
                }
            }
        } catch (\Throwable $t) {
            $this->updateCampaignStats('failed', $exception->getMessage());
        }
    }

    /**
     * Record an attempt on the recipient row without changing counters.
     */
    private function touchRecipientAttempt(?string $error = null): void
    {
        try {
            $campaignId = $this->mailData['campaign_id'] ?? null;
            if (! $campaignId) {
                return;
            }
            $recipient = CampaignRecipient::firstOrCreate(
                ['campaign_id' => $campaignId, 'email' => strtolower(trim($this->email))],
                ['status' => CampaignRecipient::STATUS_QUEUED]
            );
            $recipient->increment('attempts');
            if ($error) {
                $recipient->update(['error' => substr($error, 0, 1000)]);
            }
        } catch (\Throwable $t) {
            // Tracker must never break sending.
        }
    }

    /**
     * Replace admin-defined [keywords] in subject/body using per-recipient data.
     * Falls back to the EmailContact record, then to keyword default values.
     */
    private function personalizeMailData(): array
    {
        try {
            $keywords = EmailKeyword::activeMap();
            if (empty($keywords)) {
                return $this->mailData;
            }

            $row = $this->recipientData;
            if (empty($row)) {
                $row = EmailContact::where('email', $this->email)->first();
            }
            if (empty($row)) {
                $row = ['email' => $this->email];
            }

            $data = $this->mailData;
            if (isset($data['subject'])) {
                $data['subject'] = EmailKeyword::replaceIn($data['subject'], $row, $keywords);
            }
            if (isset($data['body'])) {
                $data['body'] = EmailKeyword::replaceIn($data['body'], $row, $keywords);
            }

            return $data;
        } catch (\Throwable $e) {
            Log::warning('Keyword personalization failed, sending raw template', [
                'to' => $this->email,
                'error' => $e->getMessage(),
            ]);

            return $this->mailData;
        }
    }

    /**
     * Update campaign statistics (realtime counters + per-recipient row).
     * Uses atomic increments so parallel queue workers stay accurate.
     *
     * @param  array{message_id?:?string, smtp_response?:?string}  $proof
     */
    private function updateCampaignStats(string $status, ?string $error = null, array $proof = []): void
    {
        $recipientStatus = match ($status) {
            'failed' => CampaignRecipient::STATUS_FAILED,
            'bounced' => CampaignRecipient::STATUS_BOUNCED,
            'skipped' => CampaignRecipient::STATUS_SKIPPED,
            default => CampaignRecipient::STATUS_SENT,
        };

        DeliveryTracker::recordOutcome(
            isset($this->mailData['campaign_id']) ? (int) $this->mailData['campaign_id'] : null,
            (string) $this->email,
            $recipientStatus,
            $error,
            $proof
        );
    }
}
