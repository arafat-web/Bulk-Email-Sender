<?php

namespace Tests\Feature;

use App\Jobs\SendEmailJob;
use App\Models\CampaignRecipient;
use App\Models\EmailAccount;
use App\Models\EmailContact;
use App\Models\OneTimeSender;
use App\Models\User;
use App\Services\DeliveryTracker;
use App\Services\EmailVerifier;
use App\Services\ImapBounceScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DeliveryAndBounceTrackingTest extends TestCase
{
    use RefreshDatabase;

    private function actingUser(): User
    {
        $user = User::create([
            'name' => 'Admin',
            'email' => 'admin_'.uniqid().'@example.com',
            'password' => Hash::make('password'),
        ]);
        $this->actingAs($user);

        return $user;
    }

    public function test_delivery_tracker_parses_smtp_250_line_and_hard_bounce_errors(): void
    {
        $debug = implode("\r\n", [
            '< 220 mx.example.com ESMTP',
            '> EHLO localhost',
            '< 250-mx.example.com',
            '< 250 OK',
            '> DATA',
            '< 250 2.0.0 OK  1733220000 abc123 - gsmtp',
        ]);

        $this->assertSame('250 2.0.0 OK  1733220000 abc123 - gsmtp', DeliveryTracker::extractFinal250Line($debug));

        $this->assertTrue(DeliveryTracker::isRecipientHardBounce('550 5.1.1 The email account that you tried to reach does not exist.'));
        $this->assertFalse(DeliveryTracker::isRecipientHardBounce('421 4.7.0 Too many messages, try again later'));
        $this->assertFalse(DeliveryTracker::isRecipientHardBounce('550 Message rejected: rate limit exceeded'));
    }

    public function test_send_email_job_marks_hard_bounce_and_updates_contact_status(): void
    {
        $user = $this->actingUser();

        $account = EmailAccount::create([
            'name' => 'Primary',
            'email' => 'sender@acme.org',
            'smtp_host' => 'smtp.acme.org',
            'smtp_port' => 587,
            'smtp_username' => 'sender@acme.org',
            'smtp_password' => 'secret',
            'smtp_encryption' => 'tls',
            'from_name' => 'Acme',
            'is_active' => true,
        ]);
        $account->setAsDefault();

        $contact = EmailContact::create([
            'email' => 'deaduser@acme.org',
            'user_id' => $user->id,
            'status' => 'active',
        ]);

        $campaign = OneTimeSender::create([
            'user_id' => $user->id,
            'type' => 'instant',
            'file_name' => 'test.csv',
            'total_email_address' => 1,
            'subject' => 'Hi',
            'body' => 'Body',
            'status' => 'queued',
        ]);

        CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'email' => 'deaduser@acme.org',
            'status' => CampaignRecipient::STATUS_QUEUED,
        ]);

        Mail::shouldReceive('purge')->once()->with('smtp');
        Mail::shouldReceive('to')->once()->with('deaduser@acme.org')->andThrow(
            new \Exception('550 5.1.1 User unknown')
        );

        $job = new SendEmailJob('deaduser@acme.org', [
            'subject' => 'Hi',
            'body' => 'Body',
            'email_account_id' => $account->id,
            'campaign_id' => $campaign->id,
        ]);
        $job->handle();

        $this->assertSame('bounced', $contact->fresh()->status);
        $this->assertSame(CampaignRecipient::STATUS_BOUNCED, CampaignRecipient::where('campaign_id', $campaign->id)->first()->status);
        $this->assertSame(1, $campaign->fresh()->bounced_count);
        $this->assertSame('completed', $campaign->fresh()->status);
    }

    public function test_send_email_job_records_smtp_message_id_and_250_response(): void
    {
        $user = $this->actingUser();

        $account = EmailAccount::create([
            'name' => 'Primary',
            'email' => 'sender@acme.org',
            'smtp_host' => 'smtp.acme.org',
            'smtp_port' => 587,
            'smtp_username' => 'sender@acme.org',
            'smtp_password' => 'secret',
            'smtp_encryption' => 'tls',
            'from_name' => 'Acme',
            'is_active' => true,
        ]);
        $account->setAsDefault();

        $campaign = OneTimeSender::create([
            'user_id' => $user->id,
            'type' => 'instant',
            'file_name' => 'ok.csv',
            'total_email_address' => 1,
            'subject' => 'Hi',
            'body' => 'Body',
            'status' => 'queued',
        ]);

        CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'email' => 'good@acme.org',
            'status' => CampaignRecipient::STATUS_QUEUED,
        ]);

        $rawEmail = (new \Symfony\Component\Mime\Email)
            ->from('sender@acme.org')
            ->to('good@acme.org')
            ->subject('Hi')
            ->text('Body');
        $envelope = \Symfony\Component\Mailer\Envelope::create($rawEmail);
        $symfonySent = new \Symfony\Component\Mailer\SentMessage($rawEmail, $envelope);
        $symfonySent->setMessageId('proof-123@acme.org');
        $symfonySent->appendDebug("< 250 2.0.0 OK queued as XYZ123\r\n");
        $laravelSent = new \Illuminate\Mail\SentMessage($symfonySent);

        $pendingMail = \Mockery::mock();
        $pendingMail->shouldReceive('send')->once()->andReturn($laravelSent);

        Mail::shouldReceive('purge')->once()->with('smtp');
        Mail::shouldReceive('to')->once()->with('good@acme.org')->andReturn($pendingMail);

        $job = new SendEmailJob('good@acme.org', [
            'subject' => 'Hi',
            'body' => 'Body',
            'email_account_id' => $account->id,
            'campaign_id' => $campaign->id,
        ]);
        $job->handle();

        $rec = CampaignRecipient::where('campaign_id', $campaign->id)->first();
        $this->assertSame(CampaignRecipient::STATUS_SENT, $rec->status);
        $this->assertSame('proof-123@acme.org', $rec->message_id);
        $this->assertSame('250 2.0.0 OK queued as XYZ123', $rec->smtp_response);
        $this->assertSame(1, $campaign->fresh()->sent_count);
        $this->assertSame('completed', $campaign->fresh()->status);
    }

    public function test_imap_bounce_scanner_parses_dsn_and_transitions_sent_recipient_to_bounced(): void
    {
        $user = $this->actingUser();

        $contact = EmailContact::create([
            'email' => 'bounced@recipient.org',
            'user_id' => $user->id,
            'status' => 'active',
        ]);

        $campaign = OneTimeSender::create([
            'user_id' => $user->id,
            'type' => 'instant',
            'file_name' => 'b.csv',
            'total_email_address' => 1,
            'sent_count' => 1,
            'status' => 'completed',
        ]);

        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'email' => 'bounced@recipient.org',
            'status' => CampaignRecipient::STATUS_SENT,
            'message_id' => 'msg-999@acme.org',
            'sent_at' => now(),
        ]);

        $rawDsn = implode("\r\n", [
            'From: Mail Delivery Subsystem <MAILER-DAEMON@mx.acme.org>',
            'Subject: Undelivered Mail Returned to Sender',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="b1"',
            '',
            '--b1',
            'Content-Type: message/delivery-status',
            '',
            'Original-Message-ID: <msg-999@acme.org>',
            'Final-Recipient: rfc822; bounced@recipient.org',
            'Action: failed',
            'Status: 5.1.1',
            'Diagnostic-Code: smtp; 550 5.1.1 <bounced@recipient.org>: Recipient address rejected: User unknown',
            '--b1--',
        ]);

        $scanner = new ImapBounceScanner;
        $parsed = $scanner->parseBounceMessage($rawDsn);

        $this->assertNotNull($parsed);
        $this->assertSame('bounced@recipient.org', $parsed['email']);
        $this->assertSame('msg-999@acme.org', $parsed['message_id']);
        $this->assertTrue($parsed['is_hard']);

        $this->assertTrue($scanner->recordBounce($parsed));

        $recipient->refresh();
        $campaign->refresh();
        $contact->refresh();

        $this->assertSame(CampaignRecipient::STATUS_BOUNCED, $recipient->status);
        $this->assertNotNull($recipient->bounced_at);
        $this->assertSame(0, $campaign->sent_count);
        $this->assertSame(1, $campaign->bounced_count);
        $this->assertSame('bounced', $contact->status);
    }

    public function test_validate_emails_endpoint_returns_detailed_breakdown_and_contact_store_blocks_disposable(): void
    {
        $this->actingUser();

        $this->instance(EmailVerifier::class, new EmailVerifier(
            fn (string $domain) => $domain === 'bad-domain.invalid'
                ? ['has_mx' => false, 'hosts' => [], 'reason' => 'No MX record']
                : ['has_mx' => true, 'hosts' => ['mx.'.$domain], 'reason' => null]
        ));

        config(['email_sender.verify_dns_mx' => true]);

        $res = $this->postJson(route('individual-emails.validate'), [
            'recipients' => 'good@acme.org, bad@bad-domain.invalid, temp@mailinator.com, bad-syntax',
        ]);

        $res->assertOk()
            ->assertJson([
                'valid_count' => 1,
                'invalid_count' => 3,
                'valid_emails' => ['good@acme.org'],
            ]);

        $this->post(route('contacts.store'), [
            'email' => 'throwaway@mailinator.com',
        ])->assertSessionHasErrors('email');
    }
}
