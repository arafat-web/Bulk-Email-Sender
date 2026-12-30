<?php

namespace App\Http\Controllers;

use App\Models\EmailAccount;
use App\Models\GreenApiInstance;
use App\Models\InboxMessage;
use App\Services\DeliveryTracker;
use App\Services\GreenApi\GreenApiClient;
use App\Services\GreenApi\GreenApiThrottleService;
use App\Services\GreenApi\GreenApiWebhookProcessor;
use App\Services\SendingThrottleService;
use App\Services\UniboxSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Throwable;

class UniboxController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index(Request $request)
    {
        $filter = (string) $request->get('filter', 'inbox');
        $channel = (string) $request->get('channel', 'all');
        $allowedChannels = ['all', 'email', 'whatsapp', 'telegram', 'max'];
        if (! in_array($channel, $allowedChannels, true)) {
            $channel = 'all';
        }

        $accountId = $request->filled('account_id') ? (int) $request->get('account_id') : null;
        $instanceId = $request->filled('instance_id') ? (int) $request->get('instance_id') : null;
        $search = trim((string) $request->get('search', ''));

        $accounts = EmailAccount::orderBy('name')->get();
        $greenInstances = GreenApiInstance::orderBy('name')->get();

        $unreadByAccount = InboxMessage::visibleInUnibox()
            ->where(fn ($q) => $q->whereNull('channel')->orWhere('channel', 'email'))
            ->inbound()
            ->unread()
            ->selectRaw('email_account_id, COUNT(*) as cnt')
            ->groupBy('email_account_id')
            ->pluck('cnt', 'email_account_id');

        $query = InboxMessage::with(['emailAccount', 'greenApiInstance', 'contact', 'campaign'])
            ->visibleInUnibox();

        if ($channel === 'email') {
            $query->where(fn ($q) => $q->whereNull('channel')->orWhere('channel', 'email'));
        } elseif ($channel !== 'all') {
            $query->where('channel', $channel);
        }

        switch ($filter) {
            case 'unread':
                $query->where('direction', 'inbound')->where('is_read', false)->where('is_archived', false);
                break;
            case 'starred':
                $query->where('is_starred', true)->where('is_archived', false);
                break;
            case 'sent':
                $query->where('direction', 'outbound')->where('is_archived', false);
                break;
            case 'archived':
                $query->where('is_archived', true);
                break;
            case 'inbox':
            default:
                $filter = 'inbox';
                $query->where('direction', 'inbound')->where('is_archived', false);
                break;
        }

        if ($accountId !== null) {
            $query->where('email_account_id', $accountId);
        }

        if ($instanceId !== null) {
            $query->where('green_api_instance_id', $instanceId);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('from_email', 'like', "%{$search}%")
                    ->orWhere('from_name', 'like', "%{$search}%")
                    ->orWhere('to_email', 'like', "%{$search}%")
                    ->orWhere('chat_id', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%")
                    ->orWhere('snippet', 'like', "%{$search}%");
            });
        }

        $messages = $query->orderByDesc('received_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $selectedMessage = null;
        $threadMessages = collect();

        if ($request->filled('message')) {
            $selectedMessage = InboxMessage::with(['emailAccount', 'greenApiInstance', 'contact', 'campaign'])
                ->visibleInUnibox()
                ->find((int) $request->get('message'));
        }

        if (! $selectedMessage && $messages->isNotEmpty()) {
            $selectedMessage = $messages->first();
        }

        if ($selectedMessage) {
            $threadMessages = InboxMessage::with(['emailAccount', 'greenApiInstance'])
                ->visibleInUnibox()
                ->where('thread_key', $selectedMessage->thread_key)
                ->orderBy('received_at')
                ->orderBy('id')
                ->get();

            // Mark unread inbound messages in this opened thread as read
            if ($request->filled('message')) {
                InboxMessage::where('thread_key', $selectedMessage->thread_key)
                    ->where('direction', 'inbound')
                    ->where('is_read', false)
                    ->update(['is_read' => true]);
                $selectedMessage->is_read = true;
            }
        }

        $counts = [
            'inbox' => InboxMessage::visibleInUnibox()->where('direction', 'inbound')->where('is_archived', false)->count(),
            'unread' => InboxMessage::visibleInUnibox()->inbound()->unread()->count(),
            'starred' => InboxMessage::visibleInUnibox()->where('is_starred', true)->where('is_archived', false)->count(),
            'sent' => InboxMessage::visibleInUnibox()->where('direction', 'outbound')->where('is_archived', false)->count(),
            'archived' => InboxMessage::visibleInUnibox()->where('is_archived', true)->count(),
            'imap_accounts' => $accounts->filter(fn (EmailAccount $a) => $a->hasImapConfigured() && $a->is_active)->count(),
            'green_instances' => $greenInstances->where('is_active', true)->count(),
        ];

        $channelCounts = [
            'all' => InboxMessage::visibleInUnibox()->where('direction', 'inbound')->where('is_archived', false)->count(),
            'email' => InboxMessage::visibleInUnibox()->where(fn ($q) => $q->whereNull('channel')->orWhere('channel', 'email'))->where('direction', 'inbound')->where('is_archived', false)->count(),
            'whatsapp' => InboxMessage::visibleInUnibox()->where('channel', 'whatsapp')->where('direction', 'inbound')->where('is_archived', false)->count(),
            'telegram' => InboxMessage::visibleInUnibox()->where('channel', 'telegram')->where('direction', 'inbound')->where('is_archived', false)->count(),
            'max' => InboxMessage::visibleInUnibox()->where('channel', 'max')->where('direction', 'inbound')->where('is_archived', false)->count(),
        ];

        return view('unibox.index', compact(
            'messages',
            'selectedMessage',
            'threadMessages',
            'accounts',
            'greenInstances',
            'unreadByAccount',
            'counts',
            'channelCounts',
            'filter',
            'channel',
            'accountId',
            'instanceId',
            'search'
        ));
    }

    public function sync(
        Request $request,
        UniboxSyncService $syncService,
        GreenApiClient $greenClient,
        GreenApiWebhookProcessor $greenProcessor
    ) {
        $accountId = $request->filled('account_id') ? (int) $request->get('account_id') : null;
        $instanceId = $request->filled('instance_id') ? (int) $request->get('instance_id') : null;

        $imapResult = $instanceId === null
            ? $syncService->syncAllAccounts($accountId, sinceDays: 14, maxPerAccount: 50)
            : ['accounts' => 0, 'replies' => 0, 'warmups' => 0, 'bounces' => 0, 'errors' => []];

        $greenEvents = 0;
        $greenErrors = [];
        $activeGreenInstances = $accountId === null
            ? GreenApiInstance::active()->when($instanceId, fn ($q) => $q->where('id', $instanceId))->get()
            : collect();
        $maxPoll = max(1, (int) config('green_api.poll_max_per_run', 50));

        if ($accountId === null) {
            foreach ($activeGreenInstances as $instance) {
                try {
                    for ($i = 0; $i < $maxPoll; $i++) {
                        $notification = $greenClient->receiveNotification($instance, receiveTimeout: 0);
                        if (! $notification) {
                            break;
                        }
                        $greenProcessor->process($instance, (array) ($notification['body'] ?? []));
                        $greenClient->deleteNotification($instance, (int) $notification['receiptId']);
                        $greenEvents++;
                    }
                    $instance->update(['last_synced_at' => now()]);
                } catch (Throwable $e) {
                    $greenErrors[] = "{$instance->name}: {$e->getMessage()}";
                }
            }
        }

        if ($imapResult['accounts'] === 0 && $activeGreenInstances->isEmpty()) {
            return back()->with('error', 'No active IMAP email accounts or GREEN-API instances configured yet.');
        }

        $parts = [];
        if ($imapResult['accounts'] > 0) {
            $parts[] = "Email ({$imapResult['accounts']} inbox): {$imapResult['replies']} repl(ies), {$imapResult['warmups']} warmup(s), {$imapResult['bounces']} bounce(s)";
        }
        if ($activeGreenInstances->isNotEmpty() && $accountId === null) {
            $parts[] = "GREEN-API ({$activeGreenInstances->count()} instance): {$greenEvents} event(s)";
        }

        $msg = 'Synced — '.implode(' · ', $parts).'.';
        $allErrors = array_merge($imapResult['errors'], $greenErrors);

        if (! empty($allErrors)) {
            return back()->with('warning', $msg.' Warnings: '.implode(' | ', array_slice($allErrors, 0, 3)));
        }

        return back()->with('success', $msg);
    }

    public function reply(
        Request $request,
        InboxMessage $message,
        SendingThrottleService $throttle,
        GreenApiClient $greenClient,
        GreenApiThrottleService $greenThrottle
    ) {
        $validated = $request->validate([
            'body' => 'required|string|max:50000',
        ]);

        if ($message->isGreenApiChannel()) {
            return $this->replyViaGreenApi($request, $message, $validated['body'], $greenClient, $greenThrottle);
        }

        $account = $message->emailAccount;
        if (! $account || ! $account->is_active) {
            return back()->with('error', 'The receiving email account is inactive or no longer available.');
        }

        $replyToEmail = $message->direction === 'inbound' ? $message->from_email : $message->to_email;
        $replySubject = str_starts_with(strtolower($message->subject), 're:')
            ? $message->subject
            : 'Re: '.$message->subject;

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

            $inReplyTo = $message->message_id ? '<'.$message->message_id.'>' : null;
            $sentMessage = Mail::raw($validated['body'], function ($mail) use ($replyToEmail, $replySubject, $inReplyTo) {
                $mail->to($replyToEmail)->subject($replySubject);
                if ($inReplyTo) {
                    $headers = $mail->getHeaders();
                    $headers->addTextHeader('In-Reply-To', $inReplyTo);
                    $headers->addTextHeader('References', $inReplyTo);
                }
            });

            $proof = DeliveryTracker::extractDeliveryProof($sentMessage);
            $throttle->recordSent($account, 1);

            InboxMessage::create([
                'channel' => 'email',
                'email_account_id' => $account->id,
                'campaign_id' => $message->campaign_id,
                'contact_id' => $message->contact_id,
                'imap_uid' => null,
                'folder' => 'Sent',
                'direction' => 'outbound',
                'delivery_status' => 'sent',
                'message_id' => $proof['message_id'] ?? null,
                'in_reply_to' => $message->message_id,
                'thread_key' => $message->thread_key,
                'from_email' => $account->email,
                'from_name' => $account->from_name ?: $account->name,
                'to_email' => $replyToEmail,
                'subject' => $replySubject,
                'body_text' => $validated['body'],
                'body_html' => null,
                'snippet' => mb_substr(preg_replace('/\s+/', ' ', $validated['body']) ?? $validated['body'], 0, 220),
                'is_read' => true,
                'is_starred' => false,
                'is_archived' => false,
                'is_warmup' => false,
                'is_bounce' => false,
                'received_at' => now(),
            ]);

            $message->update(['is_read' => true]);

            return redirect()->route('unibox.index', array_filter([
                'filter' => $request->get('filter', 'inbox'),
                'channel' => $request->get('channel'),
                'account_id' => $request->get('account_id'),
                'message' => $message->id,
            ]))->with('success', "Reply sent from {$account->email} to {$replyToEmail}.");
        } catch (Throwable $e) {
            return back()->with('error', 'Failed to send reply: '.$e->getMessage());
        }
    }

    private function replyViaGreenApi(
        Request $request,
        InboxMessage $message,
        string $body,
        GreenApiClient $greenClient,
        GreenApiThrottleService $greenThrottle
    ) {
        $instance = $message->greenApiInstance;
        if (! $instance || ! $instance->is_active) {
            return back()->with('error', 'The receiving GREEN-API instance is inactive or no longer available.');
        }

        if (empty($message->chat_id)) {
            return back()->with('error', 'Missing chat ID on this conversation.');
        }

        try {
            $quotedId = $message->direction === 'inbound' ? $message->provider_message_id : null;
            $response = $greenClient->sendMessage($instance, $message->chat_id, $body, $quotedId);
            $idMessage = isset($response['idMessage']) ? (string) $response['idMessage'] : null;

            $greenThrottle->recordSent($instance, 1);

            InboxMessage::create([
                'channel' => $instance->channel,
                'email_account_id' => null,
                'green_api_instance_id' => $instance->id,
                'campaign_id' => null,
                'contact_id' => $message->contact_id,
                'imap_uid' => null,
                'folder' => 'Sent',
                'direction' => 'outbound',
                'delivery_status' => 'sent',
                'message_id' => $idMessage,
                'provider_message_id' => $idMessage,
                'in_reply_to' => $quotedId,
                'thread_key' => $message->thread_key,
                'chat_id' => $message->chat_id,
                'from_email' => $instance->phone_number ?: $instance->name,
                'from_name' => $instance->name,
                'to_email' => $message->direction === 'inbound' ? $message->from_email : $message->to_email,
                'subject' => $message->subject,
                'body_text' => $body,
                'body_html' => null,
                'snippet' => mb_substr(preg_replace('/\s+/', ' ', $body) ?? $body, 0, 220),
                'is_read' => true,
                'is_starred' => false,
                'is_archived' => false,
                'is_warmup' => false,
                'is_bounce' => false,
                'received_at' => now(),
            ]);

            $message->update(['is_read' => true]);

            return redirect()->route('unibox.index', array_filter([
                'filter' => $request->get('filter', 'inbox'),
                'channel' => $request->get('channel'),
                'instance_id' => $request->get('instance_id'),
                'message' => $message->id,
            ]))->with('success', "{$instance->channel_label} reply sent via {$instance->name}.");
        } catch (Throwable $e) {
            return back()->with('error', "Failed to send {$instance->channel_label} reply: ".$e->getMessage());
        }
    }

    public function toggleRead(InboxMessage $message)
    {
        $message->update(['is_read' => ! $message->is_read]);

        return back()->with('success', $message->is_read ? 'Marked as read.' : 'Marked as unread.');
    }

    public function toggleStar(InboxMessage $message)
    {
        $message->update(['is_starred' => ! $message->is_starred]);

        return back();
    }

    public function toggleArchive(InboxMessage $message)
    {
        $message->update(['is_archived' => ! $message->is_archived]);

        return redirect()->route('unibox.index')
            ->with('success', $message->is_archived ? 'Conversation archived.' : 'Moved back to inbox.');
    }

    public function destroy(InboxMessage $message)
    {
        $message->delete();

        return redirect()->route('unibox.index')->with('success', 'Message removed from Unibox.');
    }
}
