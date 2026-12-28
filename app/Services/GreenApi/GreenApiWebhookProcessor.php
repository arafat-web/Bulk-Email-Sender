<?php

namespace App\Services\GreenApi;

use App\Models\EmailContact;
use App\Models\GreenApiInstance;
use App\Models\InboxMessage;
use App\Models\MessagingCampaign;
use App\Models\MessagingCampaignRecipient;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class GreenApiWebhookProcessor
{
    /**
     * Process a single GREEN-API webhook body (shared between HTTP webhook & polling).
     *
     * @return array{type: string, action: string, message_id: ?string}
     */
    public function process(GreenApiInstance $instance, array $body): array
    {
        $type = (string) ($body['typeWebhook'] ?? 'unknown');

        return match ($type) {
            'stateInstanceChanged' => $this->handleStateChanged($instance, $body),
            'outgoingMessageStatus' => $this->handleOutgoingStatus($instance, $body),
            'incomingMessageReceived', 'incomingMessageEdited' => $this->handleIncomingMessage($instance, $body),
            'outgoingAPIMessageReceived', 'outgoingMessageReceived' => $this->handleOutgoingEcho($instance, $body),
            default => ['type' => $type, 'action' => 'ignored', 'message_id' => null],
        };
    }

    private function handleStateChanged(GreenApiInstance $instance, array $body): array
    {
        $state = (string) ($body['stateInstance'] ?? '');
        if ($state !== '') {
            $instance->update([
                'status' => $state,
                'status_checked_at' => now(),
            ]);

            return ['type' => 'stateInstanceChanged', 'action' => "status:{$state}", 'message_id' => null];
        }

        return ['type' => 'stateInstanceChanged', 'action' => 'noop', 'message_id' => null];
    }

    private function handleOutgoingStatus(GreenApiInstance $instance, array $body): array
    {
        $idMessage = (string) ($body['idMessage'] ?? '');
        $rawStatus = strtolower(trim((string) ($body['status'] ?? '')));

        if ($idMessage === '' || $rawStatus === '') {
            return ['type' => 'outgoingMessageStatus', 'action' => 'noop', 'message_id' => null];
        }

        $mapped = match ($rawStatus) {
            'sent' => 'sent',
            'delivered' => 'delivered',
            'read' => 'read',
            'failed', 'noaccount', 'notingroup', 'error' => 'failed',
            default => null,
        };

        if ($mapped === null) {
            return ['type' => 'outgoingMessageStatus', 'action' => "ignored:{$rawStatus}", 'message_id' => $idMessage];
        }

        $ts = isset($body['timestamp']) && is_numeric($body['timestamp'])
            ? Carbon::createFromTimestamp((int) $body['timestamp'])
            : now();

        $rank = ['pending' => 0, 'queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => -1];

        // 1. Update campaign recipient if matched
        $recipient = MessagingCampaignRecipient::where('provider_message_id', $idMessage)->first();
        if ($recipient) {
            $currentRank = $rank[$recipient->status] ?? 0;
            $newRank = $rank[$mapped] ?? 0;

            $updates = [];
            if ($mapped === 'failed' && $currentRank < 2) {
                $updates['status'] = 'failed';
                $updates['failed_at'] = $recipient->failed_at ?? $ts;
                $updates['error_message'] = $body['description'] ?? $rawStatus;
            } elseif ($newRank > $currentRank) {
                $updates['status'] = $mapped;
                if ($mapped === 'sent') {
                    $updates['sent_at'] = $recipient->sent_at ?? $ts;
                } elseif ($mapped === 'delivered') {
                    $updates['sent_at'] = $recipient->sent_at ?? $ts;
                    $updates['delivered_at'] = $recipient->delivered_at ?? $ts;
                } elseif ($mapped === 'read') {
                    $updates['sent_at'] = $recipient->sent_at ?? $ts;
                    $updates['delivered_at'] = $recipient->delivered_at ?? $ts;
                    $updates['read_at'] = $recipient->read_at ?? $ts;
                }
            }

            if (! empty($updates)) {
                $recipient->update($updates);
                MessagingCampaign::where('id', $recipient->messaging_campaign_id)
                    ->first()
                    ?->recalculateCounters(finalizeIfComplete: true);
            }
        }

        // 2. Update Unibox outbound message delivery tick if matched
        $inboxMsg = InboxMessage::where('green_api_instance_id', $instance->id)
            ->where('provider_message_id', $idMessage)
            ->first();

        if ($inboxMsg) {
            $currentRank = $rank[$inboxMsg->delivery_status ?? 'sent'] ?? 0;
            $newRank = $rank[$mapped] ?? 0;
            if ($mapped === 'failed' && $currentRank < 2) {
                $inboxMsg->update(['delivery_status' => 'failed']);
            } elseif ($newRank > $currentRank) {
                $inboxMsg->update(['delivery_status' => $mapped]);
            }
        }

        return ['type' => 'outgoingMessageStatus', 'action' => "updated:{$mapped}", 'message_id' => $idMessage];
    }

    private function handleIncomingMessage(GreenApiInstance $instance, array $body): array
    {
        $idMessage = (string) ($body['idMessage'] ?? '');
        $senderData = (array) ($body['senderData'] ?? []);
        $chatId = (string) ($senderData['chatId'] ?? $senderData['sender'] ?? '');

        if ($chatId === '') {
            return ['type' => (string) ($body['typeWebhook'] ?? 'incomingMessageReceived'), 'action' => 'missing_chat_id', 'message_id' => $idMessage ?: null];
        }

        // Deduplicate retries from webhook + polling
        if ($idMessage !== '') {
            $exists = InboxMessage::where('green_api_instance_id', $instance->id)
                ->where('provider_message_id', $idMessage)
                ->exists();
            if ($exists) {
                return ['type' => (string) ($body['typeWebhook'] ?? 'incomingMessageReceived'), 'action' => 'duplicate', 'message_id' => $idMessage];
            }
        }

        $parsed = $this->extractMessageContent((array) ($body['messageData'] ?? []));
        $senderName = trim((string) ($senderData['senderContactName'] ?? $senderData['senderName'] ?? $senderData['chatName'] ?? ''));
        $displayPhone = PhoneNormalizer::chatIdToDisplay($senderData['sender'] ?? $chatId);
        $contact = $this->matchContact($chatId);

        $receivedAt = isset($body['timestamp']) && is_numeric($body['timestamp'])
            ? Carbon::createFromTimestamp((int) $body['timestamp'])
            : now();

        $channelLabel = $instance->channel_label;
        $snippet = mb_substr(preg_replace('/\s+/', ' ', $parsed['text']) ?? $parsed['text'], 0, 220);

        $latestCampaignRecipient = MessagingCampaignRecipient::where('chat_id', strtolower($chatId))
            ->whereNotNull('sent_at')
            ->latest('sent_at')
            ->first();

        DB::transaction(function () use ($instance, $idMessage, $chatId, $senderName, $displayPhone, $contact, $parsed, $snippet, $receivedAt, $channelLabel, $latestCampaignRecipient) {
            InboxMessage::create([
                'channel' => $instance->channel,
                'email_account_id' => null,
                'green_api_instance_id' => $instance->id,
                'campaign_id' => null,
                'contact_id' => $contact?->id ?? $latestCampaignRecipient?->contact_id,
                'imap_uid' => null,
                'folder' => strtoupper($instance->channel),
                'direction' => 'inbound',
                'delivery_status' => null,
                'message_id' => $idMessage ?: null,
                'provider_message_id' => $idMessage ?: null,
                'in_reply_to' => $parsed['quoted_id'],
                'thread_key' => InboxMessage::buildChatThreadKey($instance->id, $chatId),
                'chat_id' => strtolower($chatId),
                'from_email' => $displayPhone !== '' ? $displayPhone : $chatId,
                'from_name' => $senderName !== '' ? $senderName : ($contact?->full_name ?: $displayPhone),
                'to_email' => $instance->phone_number ?: $instance->name,
                'subject' => "{$channelLabel} chat · ".($senderName !== '' ? $senderName : $displayPhone),
                'body_text' => $parsed['text'],
                'body_html' => null,
                'snippet' => $snippet,
                'media_url' => $parsed['media_url'],
                'media_type' => $parsed['media_type'],
                'is_read' => false,
                'is_starred' => false,
                'is_archived' => false,
                'is_warmup' => false,
                'is_bounce' => false,
                'received_at' => $receivedAt,
            ]);
        });

        return ['type' => (string) ($body['typeWebhook'] ?? 'incomingMessageReceived'), 'action' => 'stored', 'message_id' => $idMessage ?: null];
    }

    private function handleOutgoingEcho(GreenApiInstance $instance, array $body): array
    {
        $idMessage = (string) ($body['idMessage'] ?? '');
        if ($idMessage !== '') {
            $exists = InboxMessage::where('green_api_instance_id', $instance->id)
                ->where('provider_message_id', $idMessage)
                ->exists();
            if ($exists) {
                return ['type' => (string) ($body['typeWebhook'] ?? 'outgoingAPIMessageReceived'), 'action' => 'duplicate', 'message_id' => $idMessage];
            }
        }

        // Only store outbound echo from phone app if we have a chatId and haven't logged it
        $senderData = (array) ($body['senderData'] ?? []);
        $chatId = (string) ($senderData['chatId'] ?? '');
        if ($chatId === '') {
            return ['type' => (string) ($body['typeWebhook'] ?? 'outgoingAPIMessageReceived'), 'action' => 'ignored', 'message_id' => $idMessage ?: null];
        }

        $parsed = $this->extractMessageContent((array) ($body['messageData'] ?? []));
        if ($parsed['text'] === '' && empty($parsed['media_url'])) {
            return ['type' => (string) ($body['typeWebhook'] ?? 'outgoingAPIMessageReceived'), 'action' => 'empty', 'message_id' => $idMessage ?: null];
        }

        $displayPhone = PhoneNormalizer::chatIdToDisplay($chatId);
        $contact = $this->matchContact($chatId);
        $receivedAt = isset($body['timestamp']) && is_numeric($body['timestamp'])
            ? Carbon::createFromTimestamp((int) $body['timestamp'])
            : now();

        InboxMessage::create([
            'channel' => $instance->channel,
            'email_account_id' => null,
            'green_api_instance_id' => $instance->id,
            'campaign_id' => null,
            'contact_id' => $contact?->id,
            'imap_uid' => null,
            'folder' => 'Sent',
            'direction' => 'outbound',
            'delivery_status' => 'sent',
            'message_id' => $idMessage ?: null,
            'provider_message_id' => $idMessage ?: null,
            'in_reply_to' => $parsed['quoted_id'],
            'thread_key' => InboxMessage::buildChatThreadKey($instance->id, $chatId),
            'chat_id' => strtolower($chatId),
            'from_email' => $instance->phone_number ?: $instance->name,
            'from_name' => $instance->name,
            'to_email' => $displayPhone !== '' ? $displayPhone : $chatId,
            'subject' => "{$instance->channel_label} chat · {$displayPhone}",
            'body_text' => $parsed['text'],
            'body_html' => null,
            'snippet' => mb_substr(preg_replace('/\s+/', ' ', $parsed['text']) ?? $parsed['text'], 0, 220),
            'media_url' => $parsed['media_url'],
            'media_type' => $parsed['media_type'],
            'is_read' => true,
            'is_starred' => false,
            'is_archived' => false,
            'is_warmup' => false,
            'is_bounce' => false,
            'received_at' => $receivedAt,
        ]);

        return ['type' => (string) ($body['typeWebhook'] ?? 'outgoingAPIMessageReceived'), 'action' => 'stored_echo', 'message_id' => $idMessage ?: null];
    }

    /**
     * @return array{text: string, media_url: ?string, media_type: ?string, quoted_id: ?string}
     */
    private function extractMessageContent(array $messageData): array
    {
        $type = (string) ($messageData['typeMessage'] ?? '');
        $quotedId = $messageData['quotedMessage']['stanzaId'] ?? null;
        $mediaUrl = null;
        $mediaType = null;
        $text = '';

        switch ($type) {
            case 'textMessage':
                $text = (string) ($messageData['textMessageData']['textMessage'] ?? '');
                break;
            case 'extendedTextMessage':
                $text = (string) ($messageData['extendedTextMessageData']['text'] ?? '');
                break;
            case 'imageMessage':
            case 'videoMessage':
            case 'documentMessage':
            case 'audioMessage':
                $fileData = (array) ($messageData['fileMessageData'] ?? []);
                $mediaUrl = $fileData['downloadUrl'] ?? null;
                $mediaType = str_replace('Message', '', $type);
                $caption = (string) ($fileData['caption'] ?? '');
                $fileName = (string) ($fileData['fileName'] ?? '');
                $text = $caption !== '' ? $caption : ("[{$mediaType}".($fileName !== '' ? ": {$fileName}" : '').']');
                break;
            case 'locationMessage':
                $loc = (array) ($messageData['locationMessageData'] ?? []);
                $lat = $loc['latitude'] ?? '';
                $lng = $loc['longitude'] ?? '';
                $text = trim('Location: '.($loc['nameLocation'] ?? '')." ({$lat}, {$lng})");
                break;
            case 'contactMessage':
                $c = (array) ($messageData['contactMessageData'] ?? []);
                $text = 'Contact: '.($c['displayName'] ?? 'Shared contact');
                break;
            case 'pollMessage':
                $poll = (array) ($messageData['pollMessageData'] ?? []);
                $text = 'Poll: '.($poll['name'] ?? 'Poll message');
                break;
            default:
                $text = (string) ($messageData['textMessageData']['textMessage']
                    ?? $messageData['extendedTextMessageData']['text']
                    ?? "[{$type}]");
                break;
        }

        return [
            'text' => trim($text),
            'media_url' => is_string($mediaUrl) && $mediaUrl !== '' ? $mediaUrl : null,
            'media_type' => $mediaType,
            'quoted_id' => is_string($quotedId) && $quotedId !== '' ? $quotedId : null,
        ];
    }

    private function matchContact(string $chatId): ?EmailContact
    {
        $chatIdLower = strtolower(trim($chatId));

        $direct = EmailContact::where('whatsapp_chat_id', $chatIdLower)->first();
        if ($direct) {
            return $direct;
        }

        $digits = PhoneNormalizer::normalize($chatIdLower);
        if ($digits === null) {
            return null;
        }

        $tail = strlen($digits) > 8 ? substr($digits, -8) : $digits;

        $candidates = EmailContact::whereNotNull('phone')
            ->where('phone', 'like', "%{$tail}%")
            ->limit(20)
            ->get();

        foreach ($candidates as $candidate) {
            if (PhoneNormalizer::normalize((string) $candidate->phone) === $digits) {
                return $candidate;
            }
        }

        return null;
    }
}
