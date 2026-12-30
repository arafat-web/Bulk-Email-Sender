<?php

namespace Tests\Feature;

use App\Jobs\SendGreenApiMessageJob;
use App\Models\EmailContact;
use App\Models\EmailKeyword;
use App\Models\GreenApiInstance;
use App\Models\InboxMessage;
use App\Models\MessagingCampaign;
use App\Models\MessagingCampaignRecipient;
use App\Models\User;
use App\Services\GreenApi\GreenApiClient;
use App\Services\GreenApi\GreenApiThrottleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class GreenApiIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(): User
    {
        static $n = 1;
        $i = $n++;

        return User::create([
            'name' => "Admin {$i}",
            'email' => "admin{$i}@example.com",
            'password' => Hash::make('password123'),
        ]);
    }

    public function test_instance_crud_encrypts_token_and_checks_status(): void
    {
        $user = $this->makeUser();

        Http::fake([
            'https://7103.api.greenapi.com/waInstance7103123456/getStateInstance/*' => Http::response([
                'stateInstance' => 'authorized',
            ], 200),
            'https://7103.api.greenapi.com/waInstance7103123456/qr/*' => Http::response([
                'type' => 'qrCode',
                'message' => 'base64qrdata',
            ], 200),
        ]);

        $this->actingAs($user)->post(route('green-api-instances.store'), [
            'name' => 'Main WhatsApp',
            'channel' => 'whatsapp',
            'phone_number' => '+8801712345678',
            'api_url' => 'https://7103.api.greenapi.com',
            'id_instance' => '7103123456',
            'api_token_instance' => 'secret-token-xyz-999',
            'daily_limit' => 50,
            'min_delay_seconds' => 10,
            'max_delay_seconds' => 30,
            'is_active' => 1,
        ])->assertRedirect();

        $instance = GreenApiInstance::firstOrFail();
        $rawToken = DB::table('green_api_instances')->where('id', $instance->id)->value('api_token_instance');
        $this->assertNotSame('secret-token-xyz-999', $rawToken);
        $this->assertSame('secret-token-xyz-999', $instance->api_token_instance);
        $this->assertTrue($instance->is_default);

        $this->actingAs($user)
            ->post(route('green-api-instances.status', $instance))
            ->assertSessionHas('success');

        $this->assertSame('authorized', $instance->fresh()->status);

        $this->actingAs($user)
            ->get(route('green-api-instances.qr', $instance))
            ->assertOk()
            ->assertJson(['ok' => true, 'type' => 'qrCode', 'message' => 'base64qrdata']);
    }

    public function test_verify_whatsapp_updates_contact_flags(): void
    {
        $user = $this->makeUser();
        $instance = GreenApiInstance::create([
            'user_id' => $user->id,
            'name' => 'WA Checker',
            'channel' => 'whatsapp',
            'api_url' => 'https://api.green-api.com',
            'id_instance' => '11001100',
            'api_token_instance' => 'tok-check',
            'status' => 'authorized',
            'is_active' => true,
            'is_default' => true,
        ]);

        $c1 = EmailContact::create([
            'email' => 'alice@example.com',
            'first_name' => 'Alice',
            'phone' => '+8801711111111',
            'user_id' => $user->id,
        ]);
        $c2 = EmailContact::create([
            'email' => 'bob@example.com',
            'first_name' => 'Bob',
            'phone' => '+8801999999999',
            'user_id' => $user->id,
        ]);

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'checkWhatsapp')) {
                $phone = $request->data()['phoneNumber'] ?? null;

                return Http::response([
                    'existsWhatsapp' => $phone === 8801711111111,
                ], 200);
            }

            return Http::response([], 404);
        });

        $this->actingAs($user)
            ->post(route('contacts.verify-whatsapp'))
            ->assertSessionHas('success');

        $this->assertTrue($c1->fresh()->whatsapp_exists);
        $this->assertSame('8801711111111@c.us', $c1->fresh()->whatsapp_chat_id);
        $this->assertFalse($c2->fresh()->whatsapp_exists);
        $this->assertNull($c2->fresh()->whatsapp_chat_id);
    }

    public function test_messaging_campaign_dispatches_replaces_keywords_and_logs_to_unibox(): void
    {
        Queue::fake();

        $user = $this->makeUser();
        $instance = GreenApiInstance::create([
            'user_id' => $user->id,
            'name' => 'Primary WA',
            'channel' => 'whatsapp',
            'phone_number' => '+8801700000000',
            'api_url' => 'https://api.green-api.com',
            'id_instance' => '22002200',
            'api_token_instance' => 'tok-send',
            'status' => 'authorized',
            'is_active' => true,
            'is_default' => true,
            'daily_limit' => 50,
            'min_delay_seconds' => 10,
            'max_delay_seconds' => 20,
        ]);

        EmailKeyword::create([
            'key' => 'first_name',
            'label' => 'First Name',
            'source_column' => 'first_name',
            'is_active' => true,
        ]);

        $contact = EmailContact::create([
            'email' => 'rahim@example.com',
            'first_name' => 'Rahim',
            'phone' => '+8801712345678',
            'user_id' => $user->id,
            'whatsapp_exists' => true,
            'whatsapp_chat_id' => '8801712345678@c.us',
        ]);

        $this->actingAs($user)->post(route('messaging-campaigns.store'), [
            'name' => 'Launch Promo',
            'channel' => 'whatsapp',
            'green_api_instance_id' => $instance->id,
            'audience_type' => 'all_contacts',
            'message_body' => 'Assalamu Alaikum [first_name]!',
            'only_verified' => 1,
            'use_keywords' => 1,
        ])->assertRedirect();

        $campaign = MessagingCampaign::firstOrFail();
        $recipient = MessagingCampaignRecipient::firstOrFail();

        $this->actingAs($user)
            ->get(route('messaging-campaigns.show', $campaign))
            ->assertOk()
            ->assertSee('Launch Promo');

        Queue::assertPushed(SendGreenApiMessageJob::class, 1);

        Http::fake([
            'https://api.green-api.com/waInstance22002200/sendMessage/*' => Http::response([
                'idMessage' => 'BAE5MSG001',
            ], 200),
        ]);

        (new SendGreenApiMessageJob($recipient->id))
            ->handle(app(GreenApiClient::class), app(GreenApiThrottleService::class));

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'sendMessage')
                && ($request['chatId'] ?? null) === '8801712345678@c.us'
                && ($request['message'] ?? null) === 'Assalamu Alaikum Rahim!';
        });

        $this->assertSame('sent', $recipient->fresh()->status);
        $this->assertSame('BAE5MSG001', $recipient->fresh()->provider_message_id);
        $this->assertSame(1, $instance->fresh()->sentTodayCount());
        $this->assertSame('completed', $campaign->fresh()->status);
        $this->assertSame(1, $campaign->fresh()->sent_count);

        $this->assertDatabaseHas('inbox_messages', [
            'channel' => 'whatsapp',
            'green_api_instance_id' => $instance->id,
            'provider_message_id' => 'BAE5MSG001',
            'direction' => 'outbound',
            'delivery_status' => 'sent',
            'contact_id' => $contact->id,
        ]);
    }

    public function test_webhook_tracks_delivery_read_and_inbound_reply_then_unibox_replies(): void
    {
        $user = $this->makeUser();
        $instance = GreenApiInstance::create([
            'user_id' => $user->id,
            'name' => 'Support Telegram',
            'channel' => 'telegram',
            'phone_number' => '+8801811112222',
            'api_url' => 'https://api.green-api.com',
            'id_instance' => '33003300',
            'api_token_instance' => 'tok-tg',
            'webhook_secret' => 'valid-secret-123',
            'status' => 'notAuthorized',
            'is_active' => true,
            'is_default' => true,
        ]);

        $campaign = MessagingCampaign::create([
            'user_id' => $user->id,
            'green_api_instance_id' => $instance->id,
            'channel' => 'telegram',
            'name' => 'TG Outreach',
            'message_body' => 'Hello TG',
            'status' => 'processing',
            'total_recipients' => 1,
            'sent_count' => 1,
        ]);

        $recipient = MessagingCampaignRecipient::create([
            'messaging_campaign_id' => $campaign->id,
            'green_api_instance_id' => $instance->id,
            'chat_id' => '8801812345678@c.us',
            'phone' => '+8801812345678',
            'status' => 'sent',
            'provider_message_id' => 'TG-MSG-100',
            'sent_at' => now(),
        ]);

        // Reject bad webhook secret
        $this->postJson(route('webhooks.green-api', ['instance' => $instance->id, 'secret' => 'wrong']), [
            'typeWebhook' => 'stateInstanceChanged',
            'stateInstance' => 'authorized',
        ])->assertForbidden();

        // 1. State change webhook
        $this->postJson(route('webhooks.green-api', ['instance' => $instance->id, 'secret' => 'valid-secret-123']), [
            'typeWebhook' => 'stateInstanceChanged',
            'stateInstance' => 'authorized',
        ])->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('authorized', $instance->fresh()->status);

        // 2. Delivery & Read webhooks update campaign funnel
        $this->postJson(route('webhooks.green-api', ['instance' => $instance->id, 'secret' => 'valid-secret-123']), [
            'typeWebhook' => 'outgoingMessageStatus',
            'idMessage' => 'TG-MSG-100',
            'status' => 'read',
        ])->assertOk();

        $this->assertSame('read', $recipient->fresh()->status);
        $this->assertSame(1, $campaign->fresh()->delivered_count);
        $this->assertSame(1, $campaign->fresh()->read_count);
        $this->assertSame('completed', $campaign->fresh()->status);

        // 3. Incoming reply stored in Unibox (and deduplicated on repeat)
        $inboundPayload = [
            'typeWebhook' => 'incomingMessageReceived',
            'idMessage' => 'IN-TG-900',
            'timestamp' => time(),
            'senderData' => [
                'chatId' => '8801812345678@c.us',
                'sender' => '8801812345678@c.us',
                'senderName' => 'Tanvir',
            ],
            'messageData' => [
                'typeMessage' => 'textMessage',
                'textMessageData' => [
                    'textMessage' => 'Interested! Send pricing.',
                ],
            ],
        ];

        $this->postJson(route('webhooks.green-api', ['instance' => $instance->id, 'secret' => 'valid-secret-123']), $inboundPayload)->assertOk();
        $this->postJson(route('webhooks.green-api', ['instance' => $instance->id, 'secret' => 'valid-secret-123']), $inboundPayload)->assertOk();

        $this->assertSame(1, InboxMessage::where('provider_message_id', 'IN-TG-900')->count());
        $inboundMsg = InboxMessage::where('provider_message_id', 'IN-TG-900')->firstOrFail();

        // 4. Reply directly from Unibox via GREEN-API
        Http::fake([
            'https://api.green-api.com/waInstance33003300/sendMessage/*' => Http::response([
                'idMessage' => 'OUT-TG-901',
            ], 200),
        ]);

        $this->actingAs($user)
            ->post(route('unibox.reply', $inboundMsg), ['body' => 'Sending details shortly!'])
            ->assertRedirect();

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'sendMessage')
                && ($request['quotedMessageId'] ?? null) === 'IN-TG-900'
                && ($request['message'] ?? null) === 'Sending details shortly!';
        });

        $this->assertDatabaseHas('inbox_messages', [
            'channel' => 'telegram',
            'provider_message_id' => 'OUT-TG-901',
            'direction' => 'outbound',
            'thread_key' => $inboundMsg->thread_key,
        ]);

        // 5. Unibox page renders channel filters cleanly and preserves channel on tab links
        $this->actingAs($user)
            ->get(route('unibox.index', ['channel' => 'telegram']))
            ->assertOk()
            ->assertSee('Interested! Send pricing.')
            ->assertSee('filter=unread&amp;channel=telegram', false);
    }

    public function test_instance_unlimited_daily_limit_and_partial_delay_validation(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->post(route('green-api-instances.store'), [
            'name' => 'Unlimited WA',
            'channel' => 'whatsapp',
            'api_url' => 'https://api.green-api.com',
            'id_instance' => '55005500',
            'api_token_instance' => 'tok-unlimited',
            'daily_limit' => 0,
            'min_delay_seconds' => null,
            'max_delay_seconds' => 30,
        ])->assertRedirect();

        $instance = GreenApiInstance::where('id_instance', '55005500')->firstOrFail();
        $this->assertNull($instance->effectiveDailyLimit());
        $this->assertTrue($instance->canSendToday());
        $this->assertSame([15, 30], $instance->effectiveDelayRange());
    }

    public function test_polling_command_processes_and_deletes_notifications(): void
    {
        $instance = GreenApiInstance::create([
            'name' => 'Local WA Poll',
            'channel' => 'whatsapp',
            'api_url' => 'https://api.green-api.com',
            'id_instance' => '44004400',
            'api_token_instance' => 'tok-poll',
            'status' => 'authorized',
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.green-api.com/waInstance44004400/receiveNotification/*' => Http::sequence()
                ->push([
                    'receiptId' => 77,
                    'body' => [
                        'typeWebhook' => 'incomingMessageReceived',
                        'idMessage' => 'POLL-MSG-1',
                        'senderData' => [
                            'chatId' => '8801755556666@c.us',
                            'senderName' => 'Sadia',
                        ],
                        'messageData' => [
                            'typeMessage' => 'textMessage',
                            'textMessageData' => ['textMessage' => 'Hello from polling!'],
                        ],
                    ],
                ], 200)
                ->push('null', 200),
            'https://api.green-api.com/waInstance44004400/deleteNotification/tok-poll/77' => Http::response(['result' => true], 200),
        ]);

        $this->artisan('green-api:poll', ['--instance' => $instance->id])
            ->assertSuccessful();

        $this->assertDatabaseHas('inbox_messages', [
            'channel' => 'whatsapp',
            'provider_message_id' => 'POLL-MSG-1',
            'from_name' => 'Sadia',
        ]);

        Http::assertSent(fn ($req) => $req->method() === 'DELETE' && str_contains($req->url(), 'deleteNotification/tok-poll/77'));
    }
}
