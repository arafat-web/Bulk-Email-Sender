<?php

namespace App\Http\Controllers;

use App\Jobs\SendGreenApiMessageJob;
use App\Models\ContactTag;
use App\Models\EmailContact;
use App\Models\EmailKeyword;
use App\Models\GreenApiInstance;
use App\Models\MessagingCampaign;
use App\Services\GreenApi\GreenApiThrottleService;
use App\Services\GreenApi\PhoneNormalizer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class MessagingCampaignController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index(Request $request)
    {
        $channel = $request->get('channel');
        $query = MessagingCampaign::with('instance')->latest();

        if (! empty($channel) && array_key_exists($channel, config('green_api.channels', []))) {
            $query->where('channel', $channel);
        }

        $campaigns = $query->paginate(15)->withQueryString();

        $summary = [
            'campaigns' => MessagingCampaign::count(),
            'sent' => (int) MessagingCampaign::sum('sent_count'),
            'delivered' => (int) MessagingCampaign::sum('delivered_count'),
            'read' => (int) MessagingCampaign::sum('read_count'),
            'failed' => (int) MessagingCampaign::sum('failed_count'),
        ];

        return view('messaging-campaigns.index', compact('campaigns', 'summary', 'channel'));
    }

    public function create()
    {
        $instances = GreenApiInstance::active()->orderByDesc('is_default')->orderBy('name')->get();
        $tags = ContactTag::where('user_id', Auth::id())->withCount(['contacts' => function ($q) {
            $q->whereNotNull('phone')->where('phone', '!=', '');
        }])->get();

        $contactsWithPhoneCount = EmailContact::where('user_id', Auth::id())
            ->whereNotNull('phone')->where('phone', '!=', '')->count();
        $untaggedWithPhoneCount = EmailContact::where('user_id', Auth::id())
            ->whereNotNull('phone')->where('phone', '!=', '')
            ->whereDoesntHave('tags')->count();
        $verifiedWhatsappCount = EmailContact::where('user_id', Auth::id())
            ->where('whatsapp_exists', true)->count();

        $keywords = EmailKeyword::where('is_active', true)->orderBy('key')->get();

        return view('messaging-campaigns.create', compact(
            'instances',
            'tags',
            'contactsWithPhoneCount',
            'untaggedWithPhoneCount',
            'verifiedWhatsappCount',
            'keywords'
        ));
    }

    public function store(Request $request, GreenApiThrottleService $throttle)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'channel' => ['required', Rule::in(array_keys(config('green_api.channels', ['whatsapp' => 'WhatsApp'])))],
            'green_api_instance_id' => 'nullable|exists:green_api_instances,id',
            'audience_type' => 'required|in:tags,all_contacts,manual',
            'tag_ids' => 'nullable|array',
            'manual_numbers' => 'nullable|string|max:100000',
            'message_body' => 'nullable|string|max:10000',
            'media_url' => 'nullable|url|max:1024',
            'media_file' => 'nullable|file|max:20480',
            'rotate_instances' => 'nullable|boolean',
            'only_verified' => 'nullable|boolean',
            'use_keywords' => 'nullable|boolean',
            'scheduled_at' => 'nullable|date',
        ]);

        if (empty(trim((string) ($validated['message_body'] ?? '')))
            && empty($validated['media_url'])
            && ! $request->hasFile('media_file')) {
            return back()
                ->withErrors(['message_body' => 'Provide a message text, media URL, or upload a file attachment.'])
                ->withInput();
        }

        $channel = $validated['channel'];
        $instance = ! empty($validated['green_api_instance_id'])
            ? GreenApiInstance::find($validated['green_api_instance_id'])
            : GreenApiInstance::getDefault($channel);

        if ($instance && $instance->channel !== $channel) {
            $channel = $instance->channel;
        }

        $hasRotatedCandidate = $request->boolean('rotate_instances')
            && GreenApiInstance::active()->channel($channel)->where('status', '!=', 'blocked')->exists();

        if (! $instance && ! $hasRotatedCandidate) {
            return back()
                ->withErrors(['green_api_instance_id' => "No active {$channel} instance configured. Add one under Channel Instances first."])
                ->withInput();
        }

        // Gather recipients cleanly with deduplication by normalized chatId
        $onlyVerified = $request->boolean('only_verified');
        $recipientsData = $this->resolveRecipients(
            $validated['audience_type'],
            $validated['tag_ids'] ?? [],
            (string) ($validated['manual_numbers'] ?? ''),
            $channel,
            $onlyVerified
        );

        if (empty($recipientsData)) {
            return back()
                ->withErrors(['audience_type' => 'No valid phone numbers matched your audience selection.'])
                ->withInput();
        }

        // Handle optional file upload
        $mediaPath = null;
        $mediaFilename = null;
        $mediaType = null;
        $mediaUrl = ! empty($validated['media_url']) ? $validated['media_url'] : null;

        if ($request->hasFile('media_file')) {
            $file = $request->file('media_file');
            $mediaFilename = $file->getClientOriginalName();
            $mediaPath = $file->store('green-api-media', 'public');
            $mediaType = $this->detectMediaType($file->getMimeType() ?: '');
        } elseif ($mediaUrl !== null) {
            $mediaFilename = basename(parse_url($mediaUrl, PHP_URL_PATH) ?: '') ?: 'attachment';
            $mediaType = $this->detectMediaTypeFromFilename($mediaFilename);
        }

        $scheduledAt = ! empty($validated['scheduled_at']) ? Carbon::parse($validated['scheduled_at']) : null;
        $isScheduledFuture = $scheduledAt && $scheduledAt->isFuture();

        $campaign = DB::transaction(function () use (
            $validated, $instance, $channel, $mediaUrl, $mediaPath, $mediaFilename, $mediaType,
            $request, $onlyVerified, $scheduledAt, $isScheduledFuture, $recipientsData
        ) {
            $campaign = MessagingCampaign::create([
                'user_id' => Auth::id(),
                'green_api_instance_id' => $instance?->id,
                'channel' => $channel,
                'name' => $validated['name'],
                'message_body' => $validated['message_body'] ?? null,
                'media_url' => $mediaUrl,
                'media_path' => $mediaPath,
                'media_filename' => $mediaFilename,
                'media_type' => $mediaType,
                'status' => $isScheduledFuture ? 'scheduled' : 'queued',
                'rotate_instances' => $request->boolean('rotate_instances'),
                'only_verified' => $onlyVerified,
                'use_keywords' => $request->boolean('use_keywords', true),
                'scheduled_at' => $scheduledAt,
                'started_at' => $isScheduledFuture ? null : now(),
                'total_recipients' => count($recipientsData),
                'pending_count' => count($recipientsData),
            ]);

            foreach ($recipientsData as $row) {
                $campaign->recipients()->create([
                    'contact_id' => $row['contact_id'],
                    'green_api_instance_id' => $instance?->id,
                    'recipient_name' => $row['name'],
                    'phone' => $row['phone'],
                    'chat_id' => $row['chat_id'],
                    'status' => $isScheduledFuture ? 'pending' : 'queued',
                    'queued_at' => $isScheduledFuture ? null : now(),
                ]);
            }

            return $campaign;
        });

        // Dispatch immediately with randomized anti-ban delays when not scheduled for future
        if (! $isScheduledFuture) {
            $this->dispatchQueuedRecipients($campaign, $instance, $throttle);
        }

        $msg = $isScheduledFuture
            ? "Campaign '{$campaign->name}' scheduled for {$scheduledAt->format('M d, Y g:i A')} ({$campaign->total_recipients} recipients)."
            : "Campaign '{$campaign->name}' queued for {$campaign->total_recipients} recipient(s) with randomized anti-ban throttling.";

        return redirect()->route('messaging-campaigns.show', $campaign)->with('success', $msg);
    }

    public function show(Request $request, MessagingCampaign $messagingCampaign)
    {
        $campaign = $messagingCampaign->load('instance');
        $statusFilter = $request->get('status');

        $recipientsQuery = $campaign->recipients()->with(['contact', 'instance'])->orderBy('id');
        if (! empty($statusFilter)) {
            $recipientsQuery->where('status', $statusFilter);
        }

        $recipients = $recipientsQuery->paginate(30)->withQueryString();

        return view('messaging-campaigns.show', compact('campaign', 'recipients', 'statusFilter'));
    }

    public function live(MessagingCampaign $messagingCampaign)
    {
        $messagingCampaign->refresh();

        return response()->json([
            'status' => $messagingCampaign->status,
            'total_recipients' => $messagingCampaign->total_recipients,
            'pending_count' => $messagingCampaign->pending_count,
            'sent_count' => $messagingCampaign->sent_count,
            'delivered_count' => $messagingCampaign->delivered_count,
            'read_count' => $messagingCampaign->read_count,
            'failed_count' => $messagingCampaign->failed_count,
            'skipped_count' => $messagingCampaign->skipped_count,
            'progress_percent' => $messagingCampaign->progress_percent,
            'delivery_rate' => $messagingCampaign->delivery_rate,
            'read_rate' => $messagingCampaign->read_rate,
        ]);
    }

    public function pause(MessagingCampaign $messagingCampaign)
    {
        if (in_array($messagingCampaign->status, ['queued', 'processing', 'scheduled'], true)) {
            $messagingCampaign->update(['status' => 'paused']);
        }

        return back()->with('success', 'Campaign paused. Queued jobs will skip sending until resumed.');
    }

    public function resume(MessagingCampaign $messagingCampaign, GreenApiThrottleService $throttle)
    {
        $instance = $messagingCampaign->instance ?? GreenApiInstance::getDefault($messagingCampaign->channel);
        $messagingCampaign->update(['status' => 'queued', 'started_at' => $messagingCampaign->started_at ?? now()]);

        $pending = $messagingCampaign->recipients()
            ->whereIn('status', ['pending', 'queued'])
            ->orderBy('id')
            ->get();

        $cumulativeDelay = 0;
        foreach ($pending as $recipient) {
            if ($instance) {
                $cumulativeDelay += $throttle->nextDelaySeconds($instance);
            }
            $recipient->update(['status' => 'queued', 'queued_at' => now()]);
            $job = new SendGreenApiMessageJob($recipient->id);
            if ($cumulativeDelay > 0) {
                $job->delay(now()->addSeconds($cumulativeDelay));
            }
            dispatch($job);
        }

        $messagingCampaign->recalculateCounters(finalizeIfComplete: true);

        return back()->with('success', "Resumed campaign with {$pending->count()} remaining recipient(s).");
    }

    public function retryFailed(MessagingCampaign $messagingCampaign, GreenApiThrottleService $throttle)
    {
        $failed = $messagingCampaign->recipients()->where('status', 'failed')->orderBy('id')->get();
        if ($failed->isEmpty()) {
            return back()->with('warning', 'No failed recipients to retry.');
        }

        $instance = $messagingCampaign->instance ?? GreenApiInstance::getDefault($messagingCampaign->channel);
        $messagingCampaign->update(['status' => 'queued', 'completed_at' => null]);

        $cumulativeDelay = 0;
        foreach ($failed as $recipient) {
            if ($instance) {
                $cumulativeDelay += $throttle->nextDelaySeconds($instance);
            }
            $recipient->update([
                'status' => 'queued',
                'error_message' => null,
                'failed_at' => null,
                'queued_at' => now(),
            ]);
            $job = new SendGreenApiMessageJob($recipient->id);
            if ($cumulativeDelay > 0) {
                $job->delay(now()->addSeconds($cumulativeDelay));
            }
            dispatch($job);
        }

        $messagingCampaign->recalculateCounters(finalizeIfComplete: true);

        return back()->with('success', "Re-queued {$failed->count()} failed recipient(s).");
    }

    public function destroy(MessagingCampaign $messagingCampaign)
    {
        if (! empty($messagingCampaign->media_path) && Storage::disk('public')->exists($messagingCampaign->media_path)) {
            Storage::disk('public')->delete($messagingCampaign->media_path);
        }

        $messagingCampaign->delete();

        return redirect()->route('messaging-campaigns.index')->with('success', 'Campaign deleted.');
    }

    private function dispatchQueuedRecipients(MessagingCampaign $campaign, ?GreenApiInstance $instance, GreenApiThrottleService $throttle): void
    {
        $recipients = $campaign->recipients()->where('status', 'queued')->orderBy('id')->get();
        $cumulativeDelay = 0;

        foreach ($recipients as $index => $recipient) {
            // Send first message right away, apply jittered anti-ban delay to subsequent ones
            if ($index > 0) {
                if ($instance) {
                    $cumulativeDelay += $throttle->nextDelaySeconds($instance);
                } else {
                    $minD = max(0, (int) config('green_api.min_delay_seconds', 15));
                    $maxD = max($minD, (int) config('green_api.max_delay_seconds', 45));
                    $cumulativeDelay += $maxD > $minD ? random_int($minD, $maxD) : $minD;
                }
            }

            $job = new SendGreenApiMessageJob($recipient->id);
            if ($cumulativeDelay > 0) {
                $job->delay(now()->addSeconds($cumulativeDelay));
            }

            dispatch($job);
        }
    }

    /**
     * @return array<int, array{contact_id: ?int, name: ?string, phone: string, chat_id: string}>
     */
    private function resolveRecipients(
        string $audienceType,
        array $tagIds,
        string $manualNumbers,
        string $channel,
        bool $onlyVerified
    ): array {
        $seen = [];
        $out = [];

        if ($audienceType === 'manual') {
            $lines = preg_split('/[\r\n,;]+/', $manualNumbers) ?: [];
            foreach ($lines as $rawLine) {
                $line = trim($rawLine);
                if ($line === '') {
                    continue;
                }

                // Support optional "phone|Name" or "Name <phone>" style
                $name = null;
                $phoneRaw = $line;
                if (str_contains($line, '|')) {
                    [$phoneRaw, $name] = array_map('trim', explode('|', $line, 2));
                }

                $chatId = PhoneNormalizer::toChatId($phoneRaw, $channel);
                if (! $chatId || isset($seen[$chatId])) {
                    continue;
                }

                $seen[$chatId] = true;
                $out[] = [
                    'contact_id' => null,
                    'name' => $name ?: null,
                    'phone' => PhoneNormalizer::chatIdToDisplay($chatId),
                    'chat_id' => $chatId,
                ];
            }

            return $out;
        }

        $query = EmailContact::where('user_id', Auth::id())
            ->where('status', 'active')
            ->whereNotNull('phone')
            ->where('phone', '!=', '');

        if ($onlyVerified && $channel === 'whatsapp') {
            $query->where('whatsapp_exists', true);
        }

        if ($audienceType === 'tags' && ! empty($tagIds)) {
            $includeUntagged = in_array('untagged', $tagIds, true);
            $numericIds = array_values(array_filter($tagIds, fn ($v) => is_numeric($v)));

            $query->where(function ($q) use ($includeUntagged, $numericIds) {
                if (! empty($numericIds)) {
                    $q->whereHas('tags', fn ($tq) => $tq->whereIn('contact_tags.id', $numericIds));
                }
                if ($includeUntagged) {
                    if (! empty($numericIds)) {
                        $q->orWhereDoesntHave('tags');
                    } else {
                        $q->whereDoesntHave('tags');
                    }
                }
            });
        }

        foreach ($query->orderBy('id')->cursor() as $contact) {
            $rawTarget = $contact->whatsapp_chat_id ?: (string) $contact->phone;
            $chatId = PhoneNormalizer::toChatId($rawTarget, $channel);
            if (! $chatId || isset($seen[$chatId])) {
                continue;
            }

            $seen[$chatId] = true;
            $out[] = [
                'contact_id' => $contact->id,
                'name' => $contact->full_name,
                'phone' => (string) $contact->phone,
                'chat_id' => $chatId,
            ];
        }

        return $out;
    }

    private function detectMediaType(string $mime): string
    {
        if (str_starts_with($mime, 'image/')) {
            return 'image';
        }
        if (str_starts_with($mime, 'video/')) {
            return 'video';
        }
        if (str_starts_with($mime, 'audio/')) {
            return 'audio';
        }

        return 'document';
    }

    private function detectMediaTypeFromFilename(string $filename): string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            return 'image';
        }
        if (in_array($ext, ['mp4', 'mov', 'avi', 'mkv', 'webm'], true)) {
            return 'video';
        }
        if (in_array($ext, ['mp3', 'ogg', 'wav', 'm4a', 'opus'], true)) {
            return 'audio';
        }

        return 'document';
    }
}
