<?php

namespace Tests\Feature;

use App\Mail\IndividualMail;
use App\Mail\SendMail;
use App\Models\CampaignLink;
use App\Models\CampaignRecipient;
use App\Models\OneTimeSender;
use App\Models\User;
use App\Services\EmailTrackingInjector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OpenClickTrackingTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        return User::create([
            'name' => 'Marketer',
            'email' => 'marketer_'.uniqid().'@example.com',
            'password' => Hash::make('password'),
        ]);
    }

    public function test_injector_wraps_outbound_links_skips_unsubscribe_and_renders_pixel_in_mailables(): void
    {
        $user = $this->makeUser();
        $campaign = OneTimeSender::create([
            'user_id' => $user->id,
            'type' => 'instant',
            'file_name' => 't.csv',
            'total_email_address' => 1,
            'subject' => 'Offer',
            'body' => '<p>Body</p>',
            'status' => 'queued',
        ]);

        $html = '<p>Visit <a href="https://example.org/promo?a=1&amp;b=2">Deal</a> or <a href="mailto:hi@example.org">Email</a> or <a href="https://app.test/unsubscribe?email=u@example.org">Unsub</a></p>';
        $prepared = app(EmailTrackingInjector::class)->prepare($html, $campaign->id, 'alice@example.org');

        $this->assertNotNull($prepared['token']);
        $this->assertNotNull($prepared['pixel_url']);
        $this->assertStringContainsString('/t/c/'.$prepared['token'].'/', $prepared['body']);
        $this->assertStringContainsString('mailto:hi@example.org', $prepared['body']);
        $this->assertStringContainsString('/unsubscribe?email=u@example.org', $prepared['body']);

        $link = CampaignLink::where('campaign_id', $campaign->id)->first();
        $this->assertNotNull($link);
        $this->assertSame('https://example.org/promo?a=1&b=2', $link->url);

        $sendMailHtml = (new SendMail(['subject' => 'Offer', 'body' => $prepared['body']], 'alice@example.org', $prepared['pixel_url']))->render();
        $this->assertStringContainsString($prepared['pixel_url'], $sendMailHtml);

        $indMailHtml = (new IndividualMail('Offer', $prepared['body'], 'alice@example.org', $prepared['pixel_url']))->render();
        $this->assertStringContainsString($prepared['pixel_url'], $indMailHtml);
    }

    public function test_open_pixel_and_click_redirect_record_unique_and_total_metrics(): void
    {
        $user = $this->makeUser();
        $campaign = OneTimeSender::create([
            'user_id' => $user->id,
            'type' => 'instant',
            'file_name' => 't.csv',
            'total_email_address' => 2,
            'sent_count' => 2,
            'status' => 'completed',
        ]);

        $recA = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'email' => 'a@example.org',
            'status' => CampaignRecipient::STATUS_SENT,
            'sent_at' => now(),
        ]);

        $recB = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'email' => 'b@example.org',
            'status' => CampaignRecipient::STATUS_SENT,
            'sent_at' => now(),
        ]);

        $link = CampaignLink::create([
            'campaign_id' => $campaign->id,
            'url' => 'https://example.org/landing',
            'url_hash' => hash('sha256', 'https://example.org/landing'),
        ]);

        // Recipient A opens twice via pixel
        $openRes = $this->get(route('track.open', ['token' => $recA->tracking_token]));
        $openRes->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(route('track.open', ['token' => $recA->tracking_token]))->assertOk();

        // Recipient B clicks link without loading open pixel (must auto-mark open + click)
        $clickRes = $this->get(route('track.click', ['token' => $recB->tracking_token, 'link' => $link->id]));
        $clickRes->assertRedirect('https://example.org/landing');

        // Recipient B clicks same link a second time
        $this->get(route('track.click', ['token' => $recB->tracking_token, 'link' => $link->id]))
            ->assertRedirect('https://example.org/landing');

        $campaign->refresh();
        $recA->refresh();
        $recB->refresh();
        $link->refresh();

        $this->assertSame(2, $recA->open_count);
        $this->assertSame(0, $recA->click_count);
        $this->assertNotNull($recB->opened_at);
        $this->assertSame(2, $recB->click_count);

        $this->assertSame(2, $campaign->unique_opens_count);
        $this->assertSame(3, $campaign->total_opens_count);
        $this->assertSame(1, $campaign->unique_clicks_count);
        $this->assertSame(2, $campaign->total_clicks_count);
        $this->assertSame(100.0, $campaign->open_rate);
        $this->assertSame(50.0, $campaign->click_rate);
        $this->assertSame(2, $link->clicks_count);
        $this->assertSame(1, $link->unique_clicks_count);
    }

    public function test_click_blocks_cross_campaign_link_tampering(): void
    {
        $user = $this->makeUser();
        $c1 = OneTimeSender::create(['user_id' => $user->id, 'file_name' => '1.csv', 'total_email_address' => 1, 'status' => 'completed']);
        $c2 = OneTimeSender::create(['user_id' => $user->id, 'file_name' => '2.csv', 'total_email_address' => 1, 'status' => 'completed']);

        $r1 = CampaignRecipient::create(['campaign_id' => $c1->id, 'email' => 'a@example.org', 'status' => CampaignRecipient::STATUS_SENT]);
        $l2 = CampaignLink::create(['campaign_id' => $c2->id, 'url' => 'https://example.org/c2', 'url_hash' => hash('sha256', 'https://example.org/c2')]);

        $this->get(route('track.click', ['token' => $r1->tracking_token, 'link' => $l2->id]))
            ->assertStatus(404);
    }

    public function test_feed_csv_export_and_report_view_include_engagement_analytics(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user);

        $campaign = OneTimeSender::create([
            'user_id' => $user->id,
            'type' => 'instant',
            'file_name' => 'r.csv',
            'subject' => 'Launch Update',
            'total_email_address' => 1,
            'sent_count' => 1,
            'unique_opens_count' => 1,
            'total_opens_count' => 1,
            'unique_clicks_count' => 1,
            'total_clicks_count' => 1,
            'status' => 'completed',
        ]);

        $rec = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'email' => 'vip@example.org',
            'status' => CampaignRecipient::STATUS_SENT,
            'sent_at' => now(),
            'opened_at' => now(),
            'open_count' => 1,
            'click_count' => 1,
            'first_clicked_at' => now(),
        ]);

        CampaignLink::create([
            'campaign_id' => $campaign->id,
            'url' => 'https://example.org/docs',
            'url_hash' => hash('sha256', 'https://example.org/docs'),
            'clicks_count' => 1,
            'unique_clicks_count' => 1,
        ]);

        $this->getJson(route('campaigns.feed', ['campaign' => $campaign, 'status' => 'clicked']))
            ->assertOk()
            ->assertJsonPath('campaign.open_rate', 100)
            ->assertJsonPath('campaign.click_rate', 100)
            ->assertJsonCount(1, 'recipients')
            ->assertJsonCount(1, 'links');

        $csv = $this->get(route('campaigns.export', $campaign))->assertOk()->streamedContent();
        $this->assertStringContainsString('vip@example.org', $csv);
        $this->assertStringContainsString('Open Rate %', $csv);

        $this->get(route('campaigns.report', $campaign))
            ->assertOk()
            ->assertSee('Launch Update')
            ->assertSee('https://example.org/docs')
            ->assertSee('vip@example.org');
    }
}
