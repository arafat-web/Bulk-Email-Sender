<?php

namespace App\Services;

use App\Models\EmailAccount;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Governs randomized per-inbox throttling, daily sending caps (including active warmup caps),
 * and multi-inbox round-robin scheduling for 50+ connected accounts.
 */
class SendingThrottleService
{
    /**
     * Compute the next delay step (in seconds) for a given account.
     * Uses random_int(min, max) when randomized throttling is configured (e.g. 60-180s),
     * otherwise falls back to the fixed interval derived from SMTP_RATE_PER_MINUTE.
     */
    public function nextDelaySeconds(EmailAccount $account, ?int $overrideMin = null, ?int $overrideMax = null): int
    {
        if ($overrideMin !== null || $overrideMax !== null) {
            $min = max(0, (int) ($overrideMin ?? 0));
            $max = max($min, (int) ($overrideMax ?? $min));
            if ($max > 0) {
                return $min === $max ? $min : random_int($min, $max);
            }
        }

        $range = $account->effectiveDelayRange();
        if ($range !== null) {
            [$min, $max] = $range;

            return $min === $max ? $min : random_int($min, $max);
        }

        $perMinute = max(1, (int) config('email_sender.rate_per_minute', 6));

        return (int) ceil(60 / $perMinute);
    }

    /**
     * Build a per-recipient dispatch schedule across one or more EmailAccounts.
     *
     * Each entry returns: ['account' => EmailAccount, 'delay_at' => Carbon]
     * - Rotates round-robin across accounts (so 50+ inboxes share the load).
     * - Applies independent randomized delays per account (e.g. 60-180s between sends on each inbox).
     * - Rolls excess sends cleanly into subsequent days when an inbox hits its daily/warmup cap.
     *
     * @param  Collection<int, EmailAccount>  $accounts
     * @return array<int, array{account: EmailAccount, delay_at: Carbon}>
     */
    public function buildDispatchSchedule(
        Collection $accounts,
        int $recipientCount,
        ?int $overrideMin = null,
        ?int $overrideMax = null,
        ?Carbon $startAt = null
    ): array {
        $accountList = $accounts->values();
        if ($accountList->isEmpty() || $recipientCount <= 0) {
            return [];
        }

        $baseTime = ($startAt ? $startAt->copy() : now());
        $accountCount = $accountList->count();

        // Track each account's scheduling cursor independently
        $cursors = [];
        foreach ($accountList as $acc) {
            $cap = $acc->effectiveDailyLimit();
            $remainingToday = $cap !== null ? max(0, $cap - $acc->sentTodayCount()) : null;

            $cursors[$acc->id] = [
                'account' => $acc,
                'day_offset' => 0,
                'sent_in_day' => 0,
                'cap_today' => $remainingToday,
                'daily_cap' => $cap,
                'current_time' => $baseTime->copy(),
                'scheduled_count' => 0,
            ];
        }

        $schedule = [];

        for ($i = 0; $i < $recipientCount; $i++) {
            $acc = $accountList[$i % $accountCount];
            $state = &$cursors[$acc->id];

            // Determine current day's slot limit for this account
            $slotCap = $state['day_offset'] === 0 ? $state['cap_today'] : $this->projectedDailyCap($acc, $state['day_offset']);

            while ($slotCap !== null && $state['sent_in_day'] >= $slotCap) {
                $state['day_offset']++;
                $state['sent_in_day'] = 0;
                $slotCap = $this->projectedDailyCap($acc, $state['day_offset']);
                // Start next day at 08:00 + random 1-15 min jitter
                $state['current_time'] = $baseTime->copy()
                    ->startOfDay()
                    ->addDays($state['day_offset'])
                    ->setTime(8, 0, 0)
                    ->addSeconds(random_int(60, 900));
            }

            if ($state['scheduled_count'] > 0 && $state['sent_in_day'] > 0) {
                $step = $this->nextDelaySeconds($acc, $overrideMin, $overrideMax);
                $state['current_time'] = $state['current_time']->copy()->addSeconds($step);
            }

            $schedule[] = [
                'account' => $acc,
                'delay_at' => $state['current_time']->copy(),
            ];

            $state['sent_in_day']++;
            $state['scheduled_count']++;
            unset($state);
        }

        return $schedule;
    }

    /**
     * Projected daily cap for an account N days from today (accounts for warmup daily ramp-up).
     */
    public function projectedDailyCap(EmailAccount $account, int $dayOffset): ?int
    {
        $limits = [];

        if ($account->daily_limit !== null && (int) $account->daily_limit > 0) {
            $limits[] = (int) $account->daily_limit;
        } else {
            $globalDefault = (int) config('email_sender.default_daily_limit', 0);
            if ($globalDefault > 0) {
                $limits[] = $globalDefault;
            }
        }

        if ($account->warmup_enabled) {
            $start = max(1, (int) ($account->warmup_start_limit ?: 5));
            $increment = max(0, (int) ($account->warmup_daily_increment ?? 5));
            $max = max($start, (int) ($account->warmup_max_limit ?: 50));
            $futureDay = max(0, ($account->warmupDayNumber() - 1) + max(0, $dayOffset));
            $limits[] = min($max, $start + ($futureDay * $increment));
        }

        return empty($limits) ? null : min($limits);
    }

    /**
     * Check whether an account currently has remaining daily quota (fresh from DB).
     */
    public function hasRemainingDailyQuota(EmailAccount $account): bool
    {
        $fresh = EmailAccount::find($account->id) ?? $account;

        return $fresh->canSendToday();
    }

    /**
     * Seconds until tomorrow's sending window (08:00 + small random jitter) for deferring over-cap jobs.
     */
    public function secondsUntilNextDailyWindow(): int
    {
        $nextWindow = now()->addDay()->startOfDay()->setTime(8, 0, 0)->addSeconds(random_int(60, 1200));

        return max(300, (int) now()->diffInSeconds($nextWindow, false));
    }

    /**
     * Atomically record N sent emails on an EmailAccount (updates emails_sent, sent_today, sent_today_date, last_used_at).
     */
    public function recordSent(EmailAccount $account, int $count = 1): void
    {
        if ($count <= 0) {
            return;
        }

        $today = now()->toDateString();

        DB::transaction(function () use ($account, $count, $today) {
            $fresh = EmailAccount::where('id', $account->id)->lockForUpdate()->first();
            if (! $fresh) {
                return;
            }

            $sameDay = $fresh->sent_today_date && $fresh->sent_today_date->toDateString() === $today;
            $fresh->emails_sent = (int) $fresh->emails_sent + $count;
            $fresh->sent_today = $sameDay ? ((int) $fresh->sent_today + $count) : $count;
            $fresh->sent_today_date = $today;
            $fresh->last_used_at = now();
            $fresh->save();
        });
    }
}
