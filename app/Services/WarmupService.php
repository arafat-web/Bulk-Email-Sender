<?php

namespace App\Services;

use App\Jobs\SendWarmupEmailJob;
use App\Models\EmailAccount;
use App\Models\WarmupLog;
use Illuminate\Support\Str;

/**
 * Self-hosted automated email warmup engine.
 *
 * 1) Daily ramp-up cap: automatically limits fresh inboxes starting low (e.g. 5/day)
 *    and ramping up daily (e.g. +5/day up to 50/day).
 * 2) Peer-to-peer warmup exchanges: when 2+ inboxes have warmup enabled, sends natural
 *    conversational emails between them with randomized delays, and auto-replies via IMAP
 *    according to each inbox's configured reply rate (plus rescues from Spam/Junk).
 */
class WarmupService
{
    private const SUBJECTS = [
        'Quick check-in for this week',
        'Following up on our earlier note',
        'Schedule sync for Thursday',
        'Quick question on the rollout timeline',
        'Notes from today’s review',
        'Confirming next steps',
        'Updated summary for your review',
        'Checking in before the weekend',
        'Quick status update',
        'Thoughts on the Q3 plan?',
        'Touching base on deliverables',
        'Brief follow-up',
    ];

    private const BODIES = [
        "Hi there,\n\nJust checking in to make sure everything is on track on your end this week. Let me know if you need anything from me before we wrap up.\n\nBest regards,",
        "Hello,\n\nHope your week is going smoothly. I reviewed the notes from earlier and everything looks solid. Happy to jump on a quick call if anything changed.\n\nThanks,",
        "Hi,\n\nWanted to drop a quick note and see how things are progressing on the latest batch. Everything on my side is moving along nicely.\n\nCheers,",
        "Hey,\n\nThanks again for the update earlier. Just confirming I have everything noted down on my calendar for next week.\n\nTalk soon,",
        "Hello,\n\nQuick check-in before the end of the day—did you get a chance to look over the latest outline? No rush at all, whenever you have a minute.\n\nBest,",
        "Hi there,\n\nAppreciate the quick turnaround earlier. Let me know if Thursday afternoon still works for a brief sync.\n\nRegards,",
    ];

    private const REPLIES = [
        "Thanks for checking in! Everything looks good on my end—will keep you posted as things move forward.",
        "Got it, appreciate the follow-up. All set from my side for this week.",
        "Sounds great! Let’s keep things moving as planned and touch base again soon.",
        "Thanks for the note! Confirmed on my end as well. Have a great rest of your day.",
        "Received—looks solid to me. I’ll follow up if anything else comes up.",
        "Appreciate the update! Thursday works well for me too.",
    ];

    public function __construct(private readonly SendingThrottleService $throttle) {}

    /**
     * Run one warmup scheduling tick across active warmup-enabled accounts.
     *
     * @return array{queued:int, accounts_processed:int, message:string}
     */
    public function runWarmupCycle(?int $onlyAccountId = null, int $maxPerAccountPerTick = 5): array
    {
        $pool = EmailAccount::active()
            ->where('warmup_enabled', true)
            ->orderBy('id')
            ->get();

        if ($pool->count() < 2) {
            return [
                'queued' => 0,
                'accounts_processed' => $pool->count(),
                'message' => 'At least 2 active warmup-enabled inboxes are required for peer-to-peer warmup exchanges (daily ramp-up caps are still enforced on campaigns).',
            ];
        }

        $senders = $onlyAccountId
            ? $pool->where('id', $onlyAccountId)->values()
            : $pool;

        $totalQueued = 0;
        $processed = 0;
        $useDelay = config('queue.default') !== 'sync';

        foreach ($senders as $sender) {
            $processed++;
            $dailyCap = $sender->warmupDailyLimit() ?? 5;
            $alreadyWarmupToday = WarmupLog::where('from_account_id', $sender->id)
                ->whereDate('created_at', now()->toDateString())
                ->whereIn('status', ['queued', 'sent', 'replied'])
                ->count();

            $remainingWarmup = max(0, $dailyCap - $alreadyWarmupToday);
            $remainingQuota = $sender->remainingDailyQuota();
            if ($remainingQuota !== null) {
                $remainingWarmup = min($remainingWarmup, $remainingQuota);
            }

            $toSchedule = min($remainingWarmup, max(1, $maxPerAccountPerTick));
            if ($toSchedule <= 0) {
                continue;
            }

            $peers = $pool->where('id', '!=', $sender->id)->values();
            if ($peers->isEmpty()) {
                continue;
            }

            $cumulativeDelay = 0;

            for ($i = 0; $i < $toSchedule; $i++) {
                /** @var EmailAccount $peer */
                $peer = $peers->random();
                $token = 'wm_'.Str::lower(Str::random(24));
                $subject = self::SUBJECTS[array_rand(self::SUBJECTS)];
                $body = self::BODIES[array_rand(self::BODIES)]."\n".($sender->from_name ?: $sender->name);

                $log = WarmupLog::create([
                    'from_account_id' => $sender->id,
                    'to_account_id' => $peer->id,
                    'warmup_token' => $token,
                    'subject' => $subject,
                    'status' => 'queued',
                ]);

                $job = new SendWarmupEmailJob(
                    warmupLogId: $log->id,
                    fromAccountId: $sender->id,
                    toEmail: $peer->email,
                    subject: $subject,
                    body: $body,
                    warmupToken: $token,
                    isReply: false,
                    inReplyTo: null
                );

                if ($useDelay) {
                    $step = $this->resolveWarmupDelay($sender);
                    $cumulativeDelay += ($i === 0 ? random_int(10, 60) : $step);
                    dispatch($job->onQueue('emails')->delay(now()->addSeconds($cumulativeDelay)));
                } else {
                    dispatch_sync($job);
                }

                $totalQueued++;
            }
        }

        return [
            'queued' => $totalQueued,
            'accounts_processed' => $processed,
            'message' => "Scheduled {$totalQueued} warmup email(s) across {$processed} warming inbox(es).",
        ];
    }

    /**
     * Detect if an incoming IMAP email belongs to our warmup engine and optionally queue an auto-reply.
     *
     * @param  array<string, mixed>  $parsed
     */
    public function handleIncomingWarmup(EmailAccount $receiver, array $parsed, bool $movedFromSpam = false): bool
    {
        $token = isset($parsed['warmup_token']) ? trim((string) $parsed['warmup_token']) : '';
        $messageId = isset($parsed['message_id']) ? trim((string) $parsed['message_id'], "<> \t\r\n") : '';
        $inReplyTo = isset($parsed['in_reply_to']) ? trim((string) $parsed['in_reply_to'], "<> \t\r\n") : '';

        $log = null;
        if ($token !== '') {
            $log = WarmupLog::where('warmup_token', $token)->first();
        }
        if (! $log && $messageId !== '') {
            $log = WarmupLog::where('message_id', $messageId)->first();
        }
        if (! $log && $inReplyTo !== '') {
            $log = WarmupLog::where('message_id', $inReplyTo)->first();
        }

        if (! $log) {
            return false;
        }

        if ($movedFromSpam && ! $log->moved_from_spam) {
            $log->moved_from_spam = true;
            $log->save();
        }

        // Only auto-reply to the initial warmup send arriving at the intended peer inbox
        if ((int) $log->to_account_id === (int) $receiver->id && $log->replied_at === null && $log->status === 'sent') {
            $replyRate = max(0, min(100, (int) ($receiver->warmup_reply_rate ?? 30)));
            if ($replyRate > 0 && random_int(1, 100) <= $replyRate && $receiver->canSendToday()) {
                $senderAccount = EmailAccount::find($log->from_account_id);
                if ($senderAccount && $senderAccount->is_active) {
                    $replySubject = str_starts_with(strtolower($log->subject), 're:')
                        ? $log->subject
                        : 'Re: '.$log->subject;
                    $replyBody = self::REPLIES[array_rand(self::REPLIES)]."\n\n".($receiver->from_name ?: $receiver->name);

                    $job = new SendWarmupEmailJob(
                        warmupLogId: $log->id,
                        fromAccountId: $receiver->id,
                        toEmail: $senderAccount->email,
                        subject: $replySubject,
                        body: $replyBody,
                        warmupToken: $log->warmup_token,
                        isReply: true,
                        inReplyTo: $log->message_id ? '<'.$log->message_id.'>' : null
                    );

                    if (config('queue.default') !== 'sync') {
                        dispatch($job->onQueue('emails')->delay(now()->addSeconds(random_int(120, 900))));
                    } else {
                        dispatch_sync($job);
                    }
                }
            }
        }

        return true;
    }

    private function resolveWarmupDelay(EmailAccount $account): int
    {
        $range = $account->effectiveDelayRange();
        if ($range !== null) {
            return $this->throttle->nextDelaySeconds($account);
        }

        // Default human-like randomized warmup delay: 60 to 180 seconds
        return random_int(60, 180);
    }
}
