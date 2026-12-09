<?php

namespace App\Jobs;

use App\Mail\IndividualMail;
use App\Models\CampaignRecipient;
use App\Models\EmailAccount;
use App\Models\EmailContact;
use App\Models\EmailKeyword;
use App\Models\OneTimeSender;
use App\Services\DeliveryTracker;
use App\Services\EmailTrackingInjector;
use App\Services\EmailVerifier;
use App\Services\SendingThrottleService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

class SendIndividualEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $emailAccount;

    protected $recipients;

    protected $subject;

    protected $body;

    protected $isBulk;

    protected $campaignId;

    // Retry / throttle settings (parity with SendEmailJob).
    // Higher tries + maxExceptions=3 lets daily-cap / rate-limit releases succeed
    // without blowing MaxAttemptsExceeded while real SMTP failures still stop at 3.
    public $tries = 10;

    public $maxExceptions = 3;

    public $backoff = [60, 300, 900]; // 1 min, 5 min, 15 min

    public $timeout = 300; // bulk batches need longer than single sends

    /**
     * Throttle SMTP usage so the remote server never sees a burst.
     * Uses the `smtp-account` named limiter (see AppServiceProvider):
     * 6 jobs/min per account (≈360/hr, under the 400/hr host cap),
     * excess released back automatically. Requires cache driver (file/database ok).
     */
    public function middleware(): array
    {
        return [new RateLimited('smtp-account')];
    }

    /**
     * Exposes the account id for the `smtp-account` rate limiter.
     * Kept public because the limiter closure cannot read protected props.
     */
    public function getEmailAccountId(): string|int|null
    {
        try {
            return $this->emailAccount->id ?? 'default';
        } catch (\Throwable $t) {
            return 'default';
        }
    }

    /**
     * Long window so back-of-queue jobs survive the drain.
     * 3,400 recipients at 360/hr ≈ 9.5h queue time — a 2h window would
     * silently expire jobs still waiting behind the rate limiter.
     */
    public function retryUntil(): \DateTime
    {
        return now()->addDays(7)->toDateTime();
    }

    /**
     * Create a new job instance.
     */
    public function __construct(EmailAccount $emailAccount, $recipients, $subject, $body, $isBulk = false, $campaignId = null)
    {
        $this->emailAccount = $emailAccount;
        $this->recipients = $recipients;
        $this->subject = $subject;
        $this->body = $body;
        $this->isBulk = $isBulk;
        $this->campaignId = $campaignId;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        try {
            $throttle = app(SendingThrottleService::class);
            if (! $throttle->hasRemainingDailyQuota($this->emailAccount)) {
                if ($this->job && config('queue.default') !== 'sync') {
                    $this->release($throttle->secondsUntilNextDailyWindow());

                    return;
                }
                foreach ((array) $this->recipients as $recipient) {
                    $this->trackRecipient((string) $recipient, 'skipped', 'Daily sending limit reached for '.$this->emailAccount->email);
                }

                return;
            }

            // Configure mail settings dynamically
            config([
                'mail.mailers.smtp.host' => $this->emailAccount->smtp_host,
                'mail.mailers.smtp.port' => $this->emailAccount->smtp_port,
                'mail.mailers.smtp.username' => $this->emailAccount->smtp_username ?: $this->emailAccount->email,
                'mail.mailers.smtp.password' => $this->emailAccount->smtp_password,
                'mail.mailers.smtp.encryption' => $this->emailAccount->smtp_encryption === 'none' ? null : $this->emailAccount->smtp_encryption,
                'mail.mailers.smtp.timeout' => (int) config('email_sender.mail_timeout', 30),
                'mail.from.address' => $this->emailAccount->email,
                'mail.from.name' => $this->emailAccount->from_name ?? 'BulkMailer',
            ]);

            // Purge the mail manager to use new config
            app('mail.manager')->purge('smtp');

            $keywords = EmailKeyword::activeMap();
            $verifier = app(EmailVerifier::class);

            if ($this->isBulk) {
                // Send bulk as individual messages to avoid exposing recipients to each other.
                // Each recipient is isolated: one 550 must not fail the whole batch
                // (that is what caused retry storms + MaxAttemptsExceeded).
                $recipients = is_array($this->recipients) ? $this->recipients : [$this->recipients];
                $sentCount = 0;
                $failedTransient = 0;
                $lastTransientError = null;
                $transientFailures = [];
                foreach ($recipients as $recipient) {
                    $verification = $verifier->verify((string) $recipient, checkDns: true, checkSmtp: false);
                    if (! $verification['valid']) {
                        $this->trackRecipient((string) $recipient, 'skipped', $verification['reason'] ?? 'Invalid email address');
                        continue;
                    }
                    if (\App\Models\EmailUnsubscribe::isUnsubscribed($recipient)) {
                        \Log::info('Skipped unsubscribed recipient: '.$recipient);
                        $this->trackRecipient($recipient, 'skipped', 'Unsubscribed');
                        continue;
                    }
                    // On a retry, don't resend rows already marked sent.
                    if ($this->attempts() > 0 && $this->campaignId && $this->isAlreadySent($recipient)) {
                        $sentCount++;
                        continue;
                    }
                    [$subject, $body] = $this->personalize($keywords, $recipient);
                    try {
                        $tracked = app(EmailTrackingInjector::class)->prepare(
                            (string) $body,
                            $this->campaignId ? (int) $this->campaignId : null,
                            (string) $recipient
                        );
                        $sentMessage = Mail::to($recipient)->send(new IndividualMail($subject, $tracked['body'], $recipient, $tracked['pixel_url']));
                        $proof = DeliveryTracker::extractDeliveryProof($sentMessage);
                        $sentCount++;
                        $this->trackRecipient($recipient, 'sent', null, $proof);
                    } catch (\Throwable $e) {
                        // Permanent 5xx (mailbox unknown, rejected content, blocked sender):
                        // record + continue, never retry the whole batch for these.
                        if ($this->isPermanentFailure($e->getMessage())) {
                            \Log::warning('Permanent send failure, skipping recipient', ['to' => $recipient, 'error' => $e->getMessage()]);
                            $outcome = DeliveryTracker::isRecipientHardBounce($e->getMessage()) ? 'bounced' : 'failed';
                            if ($outcome === 'bounced') {
                                DeliveryTracker::markContactBounced((string) $recipient);
                            }
                            $this->trackRecipient($recipient, $outcome, $e->getMessage());
                            continue;
                        }
                        // Transient (421/450/451/connection timeout/rate-limit 550):
                        // collect, do NOT mark failed yet — marking now would
                        // double-count on every retry. Thrown below for backoff.
                        $failedTransient++;
                        $lastTransientError = $e->getMessage();
                        $transientFailures[$recipient] = $e->getMessage();
                        $this->touchRecipientError($recipient, $e->getMessage());
                    }
                    // Pacing: ~1 mail / 500ms keeps us under most shared-host
                    // SMTP rate limits (avoids the 550 throttling that started this).
                    usleep(500000);
                }
                $this->updateContactsLastEmailed($recipients);
                // Increment by actual number of emails sent (total + daily counter)
                if ($sentCount > 0) {
                    $throttle->recordSent($this->emailAccount, $sentCount);
                }
                // Partial-batch handling: only transient failures reach here.
                if ($failedTransient > 0) {
                    if ($this->isFinalAttempt()) {
                        foreach ($transientFailures as $failedEmail => $failedError) {
                            $this->trackRecipient($failedEmail, 'failed', $failedError);
                        }

                        return; // counted in tracker, don't pollute failed_jobs
                    }
                    throw new \Exception('Transient SMTP failure for '.$failedTransient.' recipient(s). Last: '.$lastTransientError);
                }
            } else {
                // Send individual email (single recipient)
                $recipient = is_array($this->recipients) ? $this->recipients[0] : $this->recipients;
                $verification = $verifier->verify((string) $recipient, checkDns: true, checkSmtp: false);
                if (! $verification['valid']) {
                    $this->trackRecipient((string) $recipient, 'skipped', $verification['reason'] ?? 'Invalid email address');

                    return;
                }
                if (\App\Models\EmailUnsubscribe::isUnsubscribed($recipient)) {
                    \Log::info('Skipped unsubscribed recipient: '.$recipient);
                    $this->trackRecipient($recipient, 'skipped', 'Unsubscribed');

                    return;
                }
                try {
                    [$subject, $body] = $this->personalize($keywords, $recipient);
                    $tracked = app(EmailTrackingInjector::class)->prepare(
                        (string) $body,
                        $this->campaignId ? (int) $this->campaignId : null,
                        (string) $recipient
                    );
                    $sentMessage = Mail::to($recipient)->send(new IndividualMail($subject, $tracked['body'], $recipient, $tracked['pixel_url']));
                    $proof = DeliveryTracker::extractDeliveryProof($sentMessage);
                } catch (\Throwable $e) {
                    if ($this->isPermanentFailure($e->getMessage())) {
                        $outcome = DeliveryTracker::isRecipientHardBounce($e->getMessage()) ? 'bounced' : 'failed';
                        if ($outcome === 'bounced') {
                            DeliveryTracker::markContactBounced((string) $recipient);
                        }
                        $this->trackRecipient($recipient, $outcome, $e->getMessage());

                        return; // permanent: counted, no retry
                    }
                    if ($this->isFinalAttempt()) {
                        $this->trackRecipient($recipient, 'failed', $e->getMessage());

                        return; // final transient: counted, no MaxAttemptsExceeded noise
                    }
                    $this->touchRecipientError($recipient, $e->getMessage());
                    throw $e; // transient: backoff + retry
                }
                $this->trackRecipient($recipient, 'sent', null, $proof);
                $this->updateContactsLastEmailed([$recipient]);
                $throttle->recordSent($this->emailAccount, 1);
            }

        } catch (\Exception $e) {
            \Log::error('Individual email sending failed: '.$e->getMessage(), [
                'email_account' => $this->emailAccount->email,
                'smtp_host' => $this->emailAccount->smtp_host,
                'smtp_port' => $this->emailAccount->smtp_port,
                'error' => $e->getMessage(),
            ]);
            // Mark recipients failed so the tracker shows what went wrong.
            foreach ((array) $this->recipients as $recipient) {
                $this->trackRecipient($recipient, 'failed', $e->getMessage());
            }
            throw $e;
        }
    }

    /**
     * Report one recipient outcome to the realtime tracker (if linked to a campaign).
     * Never throws — tracking must not break sending.
     *
     * @param  array{message_id?:?string, smtp_response?:?string}  $proof
     */
    private function trackRecipient(string $email, string $outcome, ?string $error = null, array $proof = []): void
    {
        $newStatus = match ($outcome) {
            'sent' => CampaignRecipient::STATUS_SENT,
            'failed' => CampaignRecipient::STATUS_FAILED,
            'bounced' => CampaignRecipient::STATUS_BOUNCED,
            default => CampaignRecipient::STATUS_SKIPPED,
        };

        DeliveryTracker::recordOutcome(
            $this->campaignId ? (int) $this->campaignId : null,
            $email,
            $newStatus,
            $error,
            $proof
        );
    }

    /**
     * Replace admin-defined [keywords] per recipient (contact lookup + defaults).
     * Never fails the send: falls back to the raw subject/body.
     */
    private function personalize(array $keywords, string $recipient): array
    {
        try {
            if (empty($keywords)) {
                return [$this->subject, $this->body];
            }
            $row = EmailContact::where('email', $recipient)->first() ?? ['email' => $recipient];

            return [
                EmailKeyword::replaceIn($this->subject, $row, $keywords),
                EmailKeyword::replaceIn($this->body, $row, $keywords),
            ];
        } catch (\Throwable $e) {
            \Log::warning('Keyword personalization failed, sending raw content', [
                'to' => $recipient,
                'error' => $e->getMessage(),
            ]);

            return [$this->subject, $this->body];
        }
    }

    /**
     * Whether this is the last allowed attempt (job will land in
     * failed_jobs / MaxAttemptsExceeded path after this).
     */
    private function isFinalAttempt(): bool
    {
        try {
            return $this->attempts() >= $this->tries;
        } catch (\Throwable $t) {
            return true;
        }
    }

    /**
     * Permanent SMTP failures: retrying will never succeed, so record
     * them immediately and never throw (avoids retry storms).
     * Conservative list — unknown errors are treated as transient.
     */
    private function isPermanentFailure(string $message): bool
    {
        $m = strtolower($message);
        $permanent = [
            'mailbox unavailable', 'mailbox not found', 'user unknown',
            'recipient unknown', 'recipient address rejected',
            'address unknown', 'invalid mailbox', 'no such user',
            'account does not exist', 'account unavailable',
            'message rejected', // 550 content/policy rejection (your 550 case)
            'blocked', 'blacklisted', 'blacklist', 'spam',
            'authentication failed', 'authentication unsuccessful',
            'invalid login', 'invalid credentials', 'relay denied',
            'relaying denied', 'sender rejected',
            'unrouteable address', 'domain not found',
        ];
        foreach ($permanent as $needle) {
            if (str_contains($m, $needle)) {
                // "message rejected" + "exceeded"/"limit"/"throttl"/"too many"
                // is actually a rate limit -> transient, keep retrying.
                if ($needle === 'message rejected'
                    && preg_match('/exceed|limit|throttl|too many|try again|temporary|4\.\d\.\d|421|450|451/i', $message)) {
                    return false;
                }

                return true;
            }
        }
        // Bare "550" without rate-limit wording: recipient server refused
        // delivery (policy/content). Retrying 3x in backoff won't help.
        if (preg_match('/\b55[0-9]\b/', $message)
            && ! preg_match('/exceed|limit|throttl|too many|try again|temporary|4\.\d\.\d|421|450|451/i', $message)) {
            return true;
        }

        return false;
    }

    /**
     * Record attempt/error on the recipient row without bumping the
     * campaign counters (intermediate retries must not double-count).
     */
    private function touchRecipientError(string $email, string $error): void
    {
        try {
            if (! $this->campaignId || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return;
            }
            $recipient = CampaignRecipient::firstOrCreate(
                ['campaign_id' => $this->campaignId, 'email' => strtolower(trim($email))],
                ['status' => CampaignRecipient::STATUS_QUEUED]
            );
            $recipient->increment('attempts');
            $recipient->update(['error' => substr($error, 0, 1000)]);
        } catch (\Throwable $t) {
            // Tracker must never break sending.
        }
    }

    /**
     * Skip recipients already marked sent (idempotent retries).
     */
    private function isAlreadySent(string $email): bool
    {
        try {
            return CampaignRecipient::where('campaign_id', $this->campaignId)
                ->where('email', strtolower(trim($email)))
                ->where('status', CampaignRecipient::STATUS_SENT)
                ->exists();
        } catch (\Throwable $t) {
            return false;
        }
    }

    /**
     * Handle a job failure (only fires when an exception escapes handle()
     * on the final attempt — all counted paths above return normally).
     */
    public function failed(\Throwable $exception): void
    {
        \Log::error('Individual email job finally failed: '.$exception->getMessage());
        try {
            if (! $this->campaignId) {
                return;
            }
            foreach ((array) $this->recipients as $recipient) {
                if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                $existing = CampaignRecipient::where('campaign_id', $this->campaignId)
                    ->where('email', strtolower(trim($recipient)))
                    ->first();
                // Only count if not already tracked (avoids double count
                // against the final-attempt paths in handle()).
                if (! $existing || ! in_array($existing->status, [CampaignRecipient::STATUS_FAILED, CampaignRecipient::STATUS_BOUNCED, CampaignRecipient::STATUS_SENT], true)) {
                    $outcome = DeliveryTracker::isRecipientHardBounce($exception->getMessage()) ? 'bounced' : 'failed';
                    if ($outcome === 'bounced') {
                        DeliveryTracker::markContactBounced((string) $recipient);
                    }
                    $this->trackRecipient($recipient, $outcome, $exception->getMessage());
                }
            }
        } catch (\Throwable $t) {
            Log::warning('Failed-hook tracker update failed: '.$t->getMessage());
        }
    }

    /**
     * Update last_emailed_at for contacts.
     */
    private function updateContactsLastEmailed($recipients): void
    {
        try {
            $emails = is_array($recipients) ? $recipients : [$recipients];

            EmailContact::whereIn('email', $emails)
                ->update(['last_emailed_at' => now()]);

        } catch (\Exception $e) {
            \Log::warning('Failed to update contact last_emailed_at: '.$e->getMessage());
        }
    }
}
