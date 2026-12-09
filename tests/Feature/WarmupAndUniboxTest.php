<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\EmailContact;
use App\Models\InboxMessage;
use App\Models\User;
use App\Models\WarmupLog;
use App\Services\ImapClient;
use App\Services\UniboxSyncService;
use App\Services\WarmupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class WarmupAndUniboxTest extends TestCase
{
    use RefreshDatabase;

    private function makeAccount(array $overrides = []): EmailAccount
    {
        static $n = 1;
        $i = $n++;

        return EmailAccount::create(array_merge([
            'name' => "Sales {$i}",
            'email' => "sales{$i}@example.com",
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 587,
            'smtp_username' => "sales{$i}@example.com",
            'smtp_password' => 'secret123',
            'smtp_encryption' => 'tls',
            'from_name' => "Rep {$i}",
            'is_active' => true,
            'is_default' => $i === 1,
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
        ], $overrides));
    }

    public function test_warmup_cycle_exchanges_emails_and_handles_auto_reply(): void
    {
        Mail::fake();

        $acc1 = $this->makeAccount([
            'warmup_enabled' => true,
            'warmup_started_at' => now()->toDateString(),
            'warmup_start_limit' => 2,
            'warmup_daily_increment' => 5,
            'warmup_max_limit' => 40,
            'warmup_reply_rate' => 100,
        ]);
        $acc2 = $this->makeAccount([
            'warmup_enabled' => true,
            'warmup_started_at' => now()->toDateString(),
            'warmup_start_limit' => 2,
            'warmup_daily_increment' => 5,
            'warmup_max_limit' => 40,
            'warmup_reply_rate' => 100,
        ]);

        $res = app(WarmupService::class)->runWarmupCycle(maxPerAccountPerTick: 1);
        $this->assertSame(2, $res['queued']);
        $this->assertSame(2, WarmupLog::where('status', 'sent')->count());

        $log = WarmupLog::where('from_account_id', $acc1->id)->firstOrFail();

        // Simulate the peer receiving the warmup email via IMAP sync
        $rawWarmup = implode("\r\n", [
            "From: {$acc1->from_name} <{$acc1->email}>",
            "To: {$acc2->email}",
            "Subject: {$log->subject}",
            'Message-ID: <warmup-123@example.com>',
            "X-BulkMailer-Warmup: {$log->warmup_token}",
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Just checking in this week.',
        ]);

        $parsed = ImapClient::parseRawEmail($rawWarmup);
        $inboxMsg = app(UniboxSyncService::class)->ingestParsedEmail($acc2, $parsed, imapUid: 101, movedFromSpam: true);

        // Warmup email is flagged as warmup (hidden from Unibox) and triggers auto-reply
        $this->assertTrue($inboxMsg->is_warmup);
        $this->assertSame(0, InboxMessage::visibleInUnibox()->count());

        $log->refresh();
        $this->assertTrue($log->moved_from_spam);
        $this->assertSame('replied', $log->status);
        $this->assertNotNull($log->replied_at);
    }

    public function test_unibox_parses_mime_links_contact_and_sends_reply_from_receiving_inbox(): void
    {
        Mail::fake();

        $user = User::create([
            'name' => 'Unibox Admin',
            'email' => 'unibox_admin@example.com',
            'password' => Hash::make('password'),
        ]);
        $inbox = $this->makeAccount(['email' => 'rep@company.com']);

        $contact = EmailContact::create([
            'user_id' => $user->id,
            'name' => 'Jane Prospect',
            'email' => 'jane@client.org',
            'is_active' => true,
        ]);

        $rawReply = implode("\r\n", [
            'From: Jane Prospect <jane@client.org>',
            'To: rep@company.com',
            'Subject: Re: Partnership Proposal',
            'Message-ID: <reply-99@client.org>',
            'Date: Wed, 09 Dec 2026 12:30:00 +0000',
            'Content-Type: multipart/alternative; boundary="bnd123"',
            '',
            '--bnd123',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            'Hi there=2C interested in learning more!',
            '--bnd123',
            'Content-Type: text/html; charset=UTF-8',
            '',
            '<p>Hi there, interested in learning more!</p>',
            '--bnd123--',
        ]);

        $parsed = ImapClient::parseRawEmail($rawReply);
        $stored = app(UniboxSyncService::class)->ingestParsedEmail($inbox, $parsed, imapUid: 55);

        $this->assertFalse($stored->is_warmup);
        $this->assertFalse($stored->is_bounce);
        $this->assertSame($contact->id, $stored->contact_id);
        $this->assertStringContainsString('interested in learning more!', $stored->body_text);

        // Visit Unibox UI
        $this->actingAs($user)
            ->get(route('unibox.index', ['message' => $stored->id]))
            ->assertOk()
            ->assertSee('Partnership Proposal')
            ->assertSee('jane@client.org');

        // Send reply directly from Unibox via the receiving inbox
        $this->actingAs($user)
            ->post(route('unibox.reply', $stored), [
                'body' => 'Great! Let us schedule a quick call tomorrow.',
            ])
            ->assertRedirect();

        $this->assertSame(1, InboxMessage::where('thread_key', $stored->thread_key)->where('direction', 'outbound')->count());
        $this->assertSame(1, $inbox->fresh()->sentTodayCount());

        // Visit Warmup UI and toggle settings
        $this->actingAs($user)
            ->get(route('warmup.index'))
            ->assertOk()
            ->assertSee('rep@company.com');

        $this->actingAs($user)
            ->put(route('warmup.settings', $inbox), [
                'warmup_enabled' => '1',
                'warmup_start_limit' => 10,
                'warmup_daily_increment' => 5,
                'warmup_max_limit' => 60,
                'warmup_reply_rate' => 35,
                'daily_limit' => 60,
                'min_delay_seconds' => 60,
                'max_delay_seconds' => 180,
            ])
            ->assertRedirect();

        $inbox->refresh();
        $this->assertTrue($inbox->warmup_enabled);
        $this->assertSame(60, $inbox->min_delay_seconds);
        $this->assertSame(180, $inbox->max_delay_seconds);
        $this->assertSame(60, $inbox->daily_limit);
    }
}
