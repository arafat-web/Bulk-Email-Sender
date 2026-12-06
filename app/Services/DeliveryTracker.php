<?php

namespace App\Services;

use App\Models\CampaignRecipient;
use App\Models\EmailContact;
use App\Models\OneTimeSender;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\Log;

/**
 * Shared delivery-proof & bounce helper for mail jobs and bounce scanners.
 */
class DeliveryTracker
{
    /**
     * Extract transport Message-ID and final SMTP 250 acceptance line.
     *
     * @return array{message_id:?string, smtp_response:?string}
     */
    public static function extractDeliveryProof(mixed $sentMessage): array
    {
        if (! $sentMessage instanceof SentMessage) {
            return ['message_id' => null, 'smtp_response' => null];
        }

        $messageId = null;
        $smtpResponse = null;

        try {
            $rawId = $sentMessage->getMessageId();
            if (is_string($rawId) && trim($rawId) !== '') {
                $messageId = mb_substr(trim($rawId, '<> '), 0, 255);
            }
        } catch (\Throwable $t) {
            // Some drivers/fakes leave messageId uninitialized.
        }

        try {
            $debug = (string) $sentMessage->getDebug();
            $smtpResponse = self::extractFinal250Line($debug);
        } catch (\Throwable $t) {
            // Non-SMTP transports may not expose debug transcript.
        }

        return [
            'message_id' => $messageId,
            'smtp_response' => $smtpResponse,
        ];
    }

    /**
     * Pull the last `< 250 ...` acceptance line from Symfony Mailer's SMTP debug log.
     */
    public static function extractFinal250Line(string $debug): ?string
    {
        if (trim($debug) === '') {
            return null;
        }

        $lines = preg_split('/\r\n|\r|\n/', $debug) ?: [];
        $last250 = null;
        foreach ($lines as $line) {
            $clean = trim($line);
            if (str_starts_with($clean, '< ')) {
                $clean = trim(substr($clean, 2));
            }
            if (preg_match('/^250[\s-]/', $clean)) {
                $last250 = $clean;
            }
        }

        return $last250 ? mb_substr($last250, 0, 500) : null;
    }

    /**
     * True when the SMTP error specifically indicates the recipient mailbox/domain
     * does not exist (as opposed to sender auth failure or rate limit).
     */
    public static function isRecipientHardBounce(string $message): bool
    {
        $m = strtolower($message);

        // Rate-limit / temporary deferrals are never hard bounces
        if (preg_match('/exceed|limit|throttl|too many|try again|temporary|4\.\d\.\d|\b421\b|\b450\b|\b451\b/i', $message)) {
            return false;
        }

        $needles = [
            'mailbox unavailable',
            'mailbox not found',
            'user unknown',
            'recipient unknown',
            'recipient address rejected',
            'address unknown',
            'invalid mailbox',
            'no such user',
            'account does not exist',
            'account unavailable',
            'unrouteable address',
            'domain not found',
            'does not exist',
            '5.1.1',
            '5.1.2',
        ];

        foreach ($needles as $needle) {
            if (str_contains($m, $needle)) {
                return true;
            }
        }

        return (bool) preg_match('/\b55[013]\b/', $message);
    }

    /**
     * Mark matching EmailContact(s) as bounced (preserving unsubscribed contacts).
     */
    public static function markContactBounced(string $email): void
    {
        try {
            $normalized = strtolower(trim($email));
            if ($normalized === '') {
                return;
            }

            EmailContact::whereRaw('LOWER(email) = ?', [$normalized])
                ->where('status', '!=', 'unsubscribed')
                ->update(['status' => 'bounced']);
        } catch (\Throwable $t) {
            Log::warning('Failed to mark contact bounced: '.$t->getMessage());
        }
    }

    /**
     * Record a recipient outcome on CampaignRecipient and update campaign counters atomically.
     *
     * @param  array{message_id?:?string, smtp_response?:?string}  $proof
     */
    public static function recordOutcome(
        ?int $campaignId,
        string $email,
        string $recipientStatus,
        ?string $error = null,
        array $proof = []
    ): void {
        try {
            if (! $campaignId || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return;
            }

            $campaign = OneTimeSender::find($campaignId);
            if (! $campaign) {
                return;
            }

            $key = strtolower(trim($email));
            $existing = CampaignRecipient::where('campaign_id', $campaignId)->where('email', $key)->first();
            $previous = $existing?->status;

            $payload = [
                'status' => $recipientStatus,
                'error' => $error ? substr($error, 0, 1000) : null,
                'sent_at' => $recipientStatus === CampaignRecipient::STATUS_SENT ? now() : ($existing?->sent_at),
                'bounced_at' => $recipientStatus === CampaignRecipient::STATUS_BOUNCED ? now() : ($existing?->bounced_at),
            ];

            if (! empty($proof['message_id'])) {
                $payload['message_id'] = $proof['message_id'];
            }
            if (! empty($proof['smtp_response'])) {
                $payload['smtp_response'] = $proof['smtp_response'];
            }

            if ($previous === $recipientStatus) {
                $existing->update($payload);
            } else {
                CampaignRecipient::updateOrCreate(
                    ['campaign_id' => $campaignId, 'email' => $key],
                    $payload
                );

                $column = self::counterColumn($recipientStatus);
                if ($column) {
                    $campaign->increment($column);
                }

                $prevColumn = $previous ? self::counterColumn($previous) : null;
                if ($prevColumn && $prevColumn !== $column) {
                    $campaign->decrement($prevColumn);
                }
            }

            if ($error && $recipientStatus !== CampaignRecipient::STATUS_SENT) {
                $campaign->update(['last_error' => substr($error, 0, 1000)]);
            }

            $campaign->refresh();
            $campaign->refreshStatusFromCounters();
        } catch (\Throwable $t) {
            Log::error('Failed to update campaign stats', [
                'campaign_id' => $campaignId,
                'error' => $t->getMessage(),
            ]);
        }
    }

    private static function counterColumn(string $status): ?string
    {
        return match ($status) {
            CampaignRecipient::STATUS_SENT => 'sent_count',
            CampaignRecipient::STATUS_FAILED => 'failed_count',
            CampaignRecipient::STATUS_BOUNCED => 'bounced_count',
            CampaignRecipient::STATUS_SKIPPED => 'skipped_count',
            default => null,
        };
    }
}
