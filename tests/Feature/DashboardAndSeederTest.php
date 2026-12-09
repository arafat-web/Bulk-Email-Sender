<?php

namespace Tests\Feature;

use App\Models\EmailAccount;
use App\Models\OneTimeSender;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class DashboardAndSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_seeder_is_idempotent_and_preserves_existing_password(): void
    {
        $this->seed(AdminSeeder::class);
        $admin = User::where('email', 'admin@email.com')->first();
        $this->assertNotNull($admin);

        $admin->update(['password' => Hash::make('custom-new-password')]);

        // Running again must not throw a unique constraint error or reset password
        $this->seed(AdminSeeder::class);

        $this->assertSame(1, User::where('email', 'admin@email.com')->count());
        $this->assertTrue(Hash::check('custom-new-password', $admin->fresh()->password));
    }

    public function test_dashboard_does_not_double_count_sent_emails(): void
    {
        $user = User::create([
            'name' => 'Admin',
            'email' => 'stats_'.uniqid().'@example.com',
            'password' => Hash::make('password'),
        ]);
        $this->actingAs($user);

        EmailAccount::create([
            'name' => 'SMTP',
            'email' => 'smtp@example.com',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 587,
            'smtp_username' => 'smtp@example.com',
            'smtp_password' => 'secret',
            'smtp_encryption' => 'tls',
            'from_name' => 'SMTP',
            'emails_sent' => 15, // mirrors sent_count across both campaign types
        ]);

        OneTimeSender::create([
            'user_id' => $user->id,
            'type' => 'instant',
            'file_name' => 'a.csv',
            'total_email_address' => 20,
            'sent_count' => 10,
            'failed_count' => 10,
            'status' => 'completed',
        ]);

        OneTimeSender::create([
            'user_id' => $user->id,
            'type' => 'individual',
            'file_name' => 'ind',
            'total_email_address' => 5,
            'sent_count' => 5,
            'failed_count' => 0,
            'status' => 'completed',
        ]);

        $response = $this->get(route('home'));
        $response->assertOk();
        $response->assertViewHas('campaign_sent', 10);
        $response->assertViewHas('individual_sent', 5);
        $response->assertViewHas('total_sent', 15);
        $response->assertViewHas('unibox_unread', 0);
        $response->assertViewHas('warming_inboxes', 0);
        $response->assertViewHas('active_inboxes', 1);
    }

    public function test_unsubscribe_requires_valid_signature(): void
    {
        $this->get(route('unsubscribe.show', ['email' => 'user@example.com']))
            ->assertStatus(403);

        $this->post(route('unsubscribe.one-click', ['email' => 'user@example.com']))
            ->assertStatus(403);

        $signedShow = URL::signedRoute('unsubscribe.show', ['email' => 'user@example.com']);
        $this->get($signedShow)->assertOk()->assertSee('user@example.com');

        $signedOneClick = URL::signedRoute('unsubscribe.one-click', ['email' => 'user@example.com']);
        $this->post($signedOneClick)->assertOk();
        $this->assertDatabaseHas('email_unsubscribes', ['email' => 'user@example.com']);
    }
}
