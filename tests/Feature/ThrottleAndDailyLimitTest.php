<?php

namespace Tests\Feature;

use App\Jobs\SendEmailJob;
use App\Models\EmailAccount;
use App\Models\OneTimeSender;
use App\Services\SendingThrottleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ThrottleAndDailyLimitTest extends TestCase
{
    use RefreshDatabase;

    private function makeAccount(array $overrides = []): EmailAccount
    {
        static $n = 1;
        $i = $n++;

        return EmailAccount::create(array_merge([
            'name' => "Inbox {$i}",
            'email' => "inbox{$i}@example.com",
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 587,
            'smtp_username' => "inbox{$i}@example.com",
            'smtp_password' => 'secret123',
            'smtp_encryption' => 'tls',
            'from_name' => "Sender {$i}",
            'is_active' => true,
            'is_default' => $i === 1,
        ], $overrides));
    }

    public function test_randomized_delay_stays_within_60_to_180_seconds(): void
    {
        $account = $this->makeAccount([
            'min_delay_seconds' => 60,
            'max_delay_seconds' => 180,
        ]);

        $service = app(SendingThrottleService::class);
        $samples = [];
        for ($i = 0; $i < 25; $i++) {
            $delay = $service->nextDelaySeconds($account);
            $this->assertGreaterThanOrEqual(60, $delay);
            $this->assertLessThanOrEqual(180, $delay);
            $samples[] = $delay;
        }

        // Across 25 random samples in [60, 180], values must not all be identical
        $this->assertGreaterThan(1, count(array_unique($samples)));
    }

    public function test_multi_inbox_rotation_and_daily_cap_rollover(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00'));

        $a1 = $this->makeAccount([
            'daily_limit' => 2,
            'min_delay_seconds' => 60,
            'max_delay_seconds' => 180,
        ]);
        $a2 = $this->makeAccount([
            'daily_limit' => 2,
            'min_delay_seconds' => 60,
            'max_delay_seconds' => 180,
        ]);

        $service = app(SendingThrottleService::class);
        $schedule = $service->buildDispatchSchedule(collect([$a1, $a2]), 6);

        $this->assertCount(6, $schedule);

        // Alternates between the two accounts
        $this->assertSame($a1->id, $schedule[0]['account']->id);
        $this->assertSame($a2->id, $schedule[1]['account']->id);
        $this->assertSame($a1->id, $schedule[2]['account']->id);
        $this->assertSame($a2->id, $schedule[3]['account']->id);

        // Second send on a1 is delayed 60-180s after first send on a1
        $gapA1 = $schedule[0]['delay_at']->diffInSeconds($schedule[2]['delay_at']);
        $this->assertGreaterThanOrEqual(60, $gapA1);
        $this->assertLessThanOrEqual(180, $gapA1);

        // 5th and 6th recipients exceed the 2/day cap per inbox -> rolled over to next day
        $this->assertSame('2026-12-10', $schedule[4]['delay_at']->toDateString());
        $this->assertSame('2026-12-10', $schedule[5]['delay_at']->toDateString());

        Carbon::setTestNow();
    }

    public function test_warmup_ramp_up_controls_effective_daily_limit(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00'));

        $account = $this->makeAccount([
            'daily_limit' => 100,
            'warmup_enabled' => true,
            'warmup_started_at' => '2026-12-07', // Day 3 -> 5 + 2*5 = 15
            'warmup_start_limit' => 5,
            'warmup_daily_increment' => 5,
            'warmup_max_limit' => 50,
        ]);

        $this->assertSame(3, $account->warmupDayNumber());
        $this->assertSame(15, $account->warmupDailyLimit());
        $this->assertSame(15, $account->effectiveDailyLimit());
        $this->assertSame(30, $account->warmupProgressPercent());

        Carbon::setTestNow();
    }

    public function test_send_email_job_enforces_daily_limit_and_tracks_sent_today(): void
    {
        Mail::fake();

        $account = $this->makeAccount([
            'daily_limit' => 1,
        ]);

        $campaign = OneTimeSender::create([
            'file_name' => 'test.csv',
            'total_email_address' => 2,
            'subject' => 'Hello',
            'body' => '<p>Body</p>',
            'status' => 'queued',
        ]);

        // First send succeeds and consumes the daily quota (1/1)
        (new SendEmailJob('first@example.com', [
            'email_account_id' => $account->id,
            'subject' => 'Hello',
            'body' => '<p>Body</p>',
            'campaign_id' => $campaign->id,
        ]))->handle();

        $account->refresh();
        $this->assertSame(1, $account->sentTodayCount());
        $this->assertFalse($account->canSendToday());

        // Second send is blocked by the daily sending limit
        (new SendEmailJob('second@example.com', [
            'email_account_id' => $account->id,
            'subject' => 'Hello',
            'body' => '<p>Body</p>',
            'campaign_id' => $campaign->id,
        ]))->handle();

        $account->refresh();
        $this->assertSame(1, $account->sentTodayCount());
        $this->assertSame(1, (int) $campaign->fresh()->sent_count);
        $this->assertSame(1, (int) $campaign->fresh()->skipped_count);
    }
}
