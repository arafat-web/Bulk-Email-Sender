<?php

namespace App\Jobs;

use App\Models\EmailKeyword;
use App\Models\GreenApiInstance;
use App\Models\InboxMessage;
use App\Models\MessagingCampaign;
use App\Models\MessagingCampaignRecipient;
use App\Services\GreenApi\GreenApiClient;
use App\Services\GreenApi\GreenApiThrottleService;
use App\Services\GreenApi\PhoneNormalizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SendGreenApiMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 25;

    public int $maxExceptions = 3;

    public int $timeout = 120;

    public array $backoff = [30, 90, 180];

    public function __construct(
        public int $recipientId
    ) {}

    public function retryUntil(): \DateTime
    {
        return now()->addDays(7);
    }

    public function handle(GreenApiClient $client, GreenApiThrottleService $throttle): void
    {
        $recipient = MessagingCampaignRecipient::with(['campaign', 'contact'])
            ->find($this->recipientId);

        if (! $recipient || ! $recipient->campaign) {
            return;
        }

        $campaign = $recipient->campaign;

        // Guard: campaign paused or already finalized
        if ($campaign->status === 'paused') {
            return;
        }

        // Idempotent guard: skip if already sent/delivered/read/skipped
        if (in_array($recipient->status, ['sent', 'delivered', 'read', 'skipped'], true)) {
            return;
        }

        if ($campaign->status === 'queued' || $campaign->status === 'scheduled') {
            $campaign->update([
                'status' => 'processing',
                'started_at' => $campaign->started_at ?? now(),
            ]);
        }

        // Pick an available instance (supports multi-instance rotation + daily caps)
        $instance = $throttle->pickAvailableInstance(
            channel: $campaign->channel,
            preferredId: $recipient->green_api_instance_id ?: $campaign->green_api_instance_id,
            rotate: (bool) $campaign->rotate_instances
        );

        if (! $instance) {
            $this->failOrDeferNoInstance($recipient, $campaign);

            return;
        }

        // Build personalized text body using existing EmailKeyword system
        $body = (string) ($campaign->message_body ?? '');
        if ($campaign->use_keywords && $body !== '') {
            $row = $recipient->contact ?? [
                'full_name' => $recipient->recipient_name,
                'first_name' => $recipient->recipient_name,
                'phone' => $recipient->phone,
            ];
            $body = EmailKeyword::replaceIn($body, $row);
        }

        $recipient->increment('attempts');

        try {
            $response = $this->dispatchSend($client, $instance, $campaign, $recipient->chat_id, $body);
            $providerMessageId = isset($response['idMessage']) ? (string) $response['idMessage'] : null;

            $recipient->update([
                'green_api_instance_id' => $instance->id,
                'status' => 'sent',
                'provider_message_id' => $providerMessageId,
                'error_message' => null,
                'sent_at' => now(),
            ]);

            $throttle->recordSent($instance, 1);

            $this->logToUnibox($instance, $campaign, $recipient, $body, $providerMessageId);

            $campaign->recalculateCounters(finalizeIfComplete: true);
        } catch (Throwable $e) {
            Log::warning('SendGreenApiMessageJob failed', [
                'recipient_id' => $recipient->id,
                'campaign_id' => $campaign->id,
                'instance_id' => $instance->id,
                'error' => $e->getMessage(),
            ]);

            $isFinalAttempt = $recipient->attempts >= $this->maxExceptions;

            $recipient->update([
                'green_api_instance_id' => $instance->id,
                'status' => $isFinalAttempt ? 'failed' : 'queued',
                'error_message' => mb_substr($e->getMessage(), 0, 1000),
                'failed_at' => $isFinalAttempt ? now() : null,
            ]);

            $campaign->recalculateCounters(finalizeIfComplete: true);

            if (! $isFinalAttempt) {
                throw $e;
            }
        }
    }

    private function dispatchSend(
        GreenApiClient $client,
        GreenApiInstance $instance,
        MessagingCampaign $campaign,
        string $chatId,
        string $body
    ): array {
        if (! empty($campaign->media_path) && Storage::disk('public')->exists($campaign->media_path)) {
            $localPath = Storage::disk('public')->path($campaign->media_path);
            $fileName = $campaign->media_filename ?: basename($campaign->media_path);

            return $client->sendFileByUpload($instance, $chatId, $localPath, $fileName, $body ?: null);
        }

        if (! empty($campaign->media_url)) {
            $fileName = $campaign->media_filename ?: (basename(parse_url($campaign->media_url, PHP_URL_PATH) ?: '') ?: 'attachment');

            return $client->sendFileByUrl($instance, $chatId, $campaign->media_url, $fileName, $body ?: null);
        }

        return $client->sendMessage($instance, $chatId, $body);
    }

    private function failOrDeferNoInstance(MessagingCampaignRecipient $recipient, MessagingCampaign $campaign): void
    {
        $anyActive = GreenApiInstance::active()
            ->channel($campaign->channel)
            ->where('status', '!=', 'blocked')
            ->exists();

        if (! $anyActive) {
            $recipient->update([
                'status' => 'failed',
                'error_message' => "No active {$campaign->channel_label} instance available.",
                'failed_at' => now(),
            ]);
            $campaign->recalculateCounters(finalizeIfComplete: true);

            return;
        }

        // Daily quota reached on all active instances: defer to next day window
        $recipient->update([
            'status' => 'queued',
            'error_message' => 'Daily limit reached on all active instances; deferred until quota resets.',
        ]);

        if ($this->job && method_exists($this->job, 'release')) {
            $secondsUntilTomorrow = max(300, now()->diffInSeconds(now()->addDay()->startOfDay()->addMinutes(5)));
            $this->release($secondsUntilTomorrow);
        }
    }

    private function logToUnibox(
        GreenApiInstance $instance,
        MessagingCampaign $campaign,
        MessagingCampaignRecipient $recipient,
        string $body,
        ?string $providerMessageId
    ): void {
        if ($providerMessageId !== null) {
            $exists = InboxMessage::where('green_api_instance_id', $instance->id)
                ->where('provider_message_id', $providerMessageId)
                ->exists();
            if ($exists) {
                return;
            }
        }

        $displayPhone = PhoneNormalizer::chatIdToDisplay($recipient->chat_id);
        $mediaUrl = ! empty($campaign->media_url)
            ? $campaign->media_url
            : (! empty($campaign->media_path) ? Storage::disk('public')->url($campaign->media_path) : null);

        $text = $body !== '' ? $body : ('['.($campaign->media_type ?: 'media').': '.($campaign->media_filename ?: 'attachment').']');

        InboxMessage::create([
            'channel' => $instance->channel,
            'email_account_id' => null,
            'green_api_instance_id' => $instance->id,
            'campaign_id' => null,
            'contact_id' => $recipient->contact_id,
            'imap_uid' => null,
            'folder' => 'Sent',
            'direction' => 'outbound',
            'delivery_status' => 'sent',
            'message_id' => $providerMessageId,
            'provider_message_id' => $providerMessageId,
            'in_reply_to' => null,
            'thread_key' => InboxMessage::buildChatThreadKey($instance->id, $recipient->chat_id),
            'chat_id' => strtolower($recipient->chat_id),
            'from_email' => $instance->phone_number ?: $instance->name,
            'from_name' => $instance->name,
            'to_email' => $displayPhone !== '' ? $displayPhone : $recipient->chat_id,
            'subject' => "{$instance->channel_label} · {$campaign->name}",
            'body_text' => $text,
            'body_html' => null,
            'snippet' => mb_substr(preg_replace('/\s+/', ' ', $text) ?? $text, 0, 220),
            'media_url' => $mediaUrl,
            'media_type' => $campaign->media_type,
            'is_read' => true,
            'is_starred' => false,
            'is_archived' => false,
            'is_warmup' => false,
            'is_bounce' => false,
            'received_at' => now(),
        ]);
    }
}
