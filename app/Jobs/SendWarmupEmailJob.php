<?php

namespace App\Jobs;

use App\Models\EmailAccount;
use App\Models\WarmupLog;
use App\Services\DeliveryTracker;
use App\Services\SendingThrottleService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendWarmupEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $maxExceptions = 3;

    public $backoff = [60, 300, 900];

    public $timeout = 120;

    public function __construct(
        public int $warmupLogId,
        public int $fromAccountId,
        public string $toEmail,
        public string $subject,
        public string $body,
        public string $warmupToken,
        public bool $isReply = false,
        public ?string $inReplyTo = null
    ) {}

    public function middleware(): array
    {
        return [new RateLimited('smtp-account')];
    }

    public function getEmailAccountId(): string|int|null
    {
        return $this->fromAccountId;
    }

    public function handle(): void
    {
        $account = EmailAccount::find($this->fromAccountId);
        $log = WarmupLog::find($this->warmupLogId);

        if (! $account || ! $account->is_active || ! $log) {
            return;
        }

        $throttle = app(SendingThrottleService::class);
        if (! $throttle->hasRemainingDailyQuota($account)) {
            return;
        }

        try {
            Config::set('mail.mailers.smtp.host', $account->smtp_host);
            Config::set('mail.mailers.smtp.port', $account->smtp_port);
            Config::set('mail.mailers.smtp.username', $account->smtp_username ?: $account->email);
            Config::set('mail.mailers.smtp.password', $account->smtp_password);
            Config::set('mail.mailers.smtp.encryption', $account->smtp_encryption === 'none' ? null : $account->smtp_encryption);
            Config::set('mail.mailers.smtp.timeout', (int) config('email_sender.mail_timeout', 30));
            Config::set('mail.from.address', $account->email);
            Config::set('mail.from.name', $account->from_name ?: $account->name);

            app('mail.manager')->purge('smtp');

            $sentMessage = Mail::raw($this->body, function ($message) {
                $message->to($this->toEmail)
                    ->subject($this->subject);

                $headers = $message->getHeaders();
                $headers->addTextHeader('X-BulkMailer-Warmup', $this->warmupToken);
                if (! empty($this->inReplyTo)) {
                    $headers->addTextHeader('In-Reply-To', $this->inReplyTo);
                    $headers->addTextHeader('References', $this->inReplyTo);
                }
            });

            $proof = DeliveryTracker::extractDeliveryProof($sentMessage);
            $throttle->recordSent($account, 1);

            if ($this->isReply) {
                $log->update([
                    'status' => 'replied',
                    'replied_at' => now(),
                ]);
            } else {
                $log->update([
                    'status' => 'sent',
                    'message_id' => $proof['message_id'] ?? $log->message_id,
                    'sent_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Warmup email send failed', [
                'warmup_log_id' => $this->warmupLogId,
                'from_account_id' => $this->fromAccountId,
                'to' => $this->toEmail,
                'error' => $e->getMessage(),
            ]);

            if (! $this->isReply) {
                $log->update([
                    'status' => 'failed',
                    'error_message' => substr($e->getMessage(), 0, 1000),
                ]);
            }
        }
    }
}
