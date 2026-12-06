<?php

namespace Tests\Feature;

use App\Jobs\SendEmailJob;
use App\Models\CampaignRecipient;
use App\Models\EmailAccount;
use App\Models\EmailUnsubscribe;
use App\Models\OneTimeSender;
use App\Models\User;
use App\Services\CampaignPreflight;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class InstantCampaignTest extends TestCase
{
    use RefreshDatabase;

    private function actingUserWithDefaultAccount(): User
    {
        $user = User::create([
            'name' => 'Campaign Admin',
            'email' => 'campaign_admin_'.uniqid().'@example.com',
            'password' => Hash::make('password'),
        ]);
        $this->actingAs($user);

        $account = EmailAccount::create([
            'name' => 'Primary SMTP',
            'email' => 'sender@example.com',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 587,
            'smtp_username' => 'sender@example.com',
            'smtp_password' => 'secret',
            'smtp_encryption' => 'tls',
            'from_name' => 'Sender',
        ]);
        $account->setAsDefault();

        return $user;
    }

    public function test_import_deduplicates_and_tracks_unsubscribed_recipients(): void
    {
        $this->actingUserWithDefaultAccount();

        EmailUnsubscribe::unsubscribe('optedout@example.com', 'test');

        $preflight = \Mockery::mock(CampaignPreflight::class);
        $preflight->shouldReceive('verify')->once()->andReturn([]);
        $this->instance(CampaignPreflight::class, $preflight);

        Bus::fake();

        $csv = implode("\n", [
            'email,first_name',
            'Alice@Example.com,Alice',
            'alice@example.com,Alice Duplicate',
            'bob@example.com,Bob',
            'optedout@example.com,Opted Out',
        ]);
        $file = UploadedFile::fake()->createWithContent('recipients.csv', $csv);

        $response = $this->post(route('instant.campaign.import'), [
            'file' => $file,
            'subject' => 'Hello World',
            'body' => '<p>Campaign body</p>',
        ]);

        $campaign = OneTimeSender::first();
        $this->assertNotNull($campaign);
        $response->assertRedirect(route('campaigns.show', $campaign));

        // 2 unique queued (alice, bob) + 1 pre-skipped (optedout) = 3 total
        $this->assertSame(3, $campaign->total_email_address);
        $this->assertSame(1, $campaign->skipped_count);
        $this->assertSame('queued', $campaign->status);

        $this->assertDatabaseHas('campaign_recipients', [
            'campaign_id' => $campaign->id,
            'email' => 'optedout@example.com',
            'status' => CampaignRecipient::STATUS_SKIPPED,
        ]);

        // Dispatched exactly once per unique non-unsubscribed recipient
        Bus::assertDispatchedTimes(SendEmailJob::class, 2);
    }

    public function test_import_rolls_back_when_all_recipients_are_unsubscribed(): void
    {
        $this->actingUserWithDefaultAccount();

        EmailUnsubscribe::unsubscribe('only@example.com', 'test');

        $preflight = \Mockery::mock(CampaignPreflight::class);
        $preflight->shouldReceive('verify')->once()->andReturn([]);
        $this->instance(CampaignPreflight::class, $preflight);

        Bus::fake();

        $file = UploadedFile::fake()->createWithContent('all-unsub.csv', "email,first_name\nonly@example.com,Only\n");

        $response = $this->post(route('instant.campaign.import'), [
            'file' => $file,
            'subject' => 'Hello',
            'body' => '<p>Body</p>',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $this->assertSame(0, OneTimeSender::count());
        Bus::assertNothingDispatched();
    }
}
