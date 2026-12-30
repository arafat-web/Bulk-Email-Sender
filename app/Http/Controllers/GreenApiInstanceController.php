<?php

namespace App\Http\Controllers;

use App\Models\GreenApiInstance;
use App\Services\GreenApi\GreenApiClient;
use App\Services\GreenApi\GreenApiThrottleService;
use App\Services\GreenApi\GreenApiWebhookProcessor;
use App\Services\GreenApi\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class GreenApiInstanceController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index(Request $request)
    {
        $channel = $request->get('channel');

        $query = GreenApiInstance::query()->orderByDesc('is_default')->orderBy('name');
        if (! empty($channel) && array_key_exists($channel, config('green_api.channels', []))) {
            $query->where('channel', $channel);
        }

        $instances = $query->get();

        $stats = [
            'total' => $instances->count(),
            'active' => $instances->where('is_active', true)->count(),
            'authorized' => $instances->where('status', 'authorized')->count(),
            'sent_today' => $instances->sum(fn (GreenApiInstance $i) => $i->sentTodayCount()),
        ];

        return view('green-api.instances.index', compact('instances', 'stats', 'channel'));
    }

    public function create()
    {
        $instance = new GreenApiInstance([
            'channel' => 'whatsapp',
            'api_url' => config('green_api.default_api_url', 'https://api.green-api.com'),
            'daily_limit' => config('green_api.default_daily_limit', 100),
            'min_delay_seconds' => config('green_api.min_delay_seconds', 15),
            'max_delay_seconds' => config('green_api.max_delay_seconds', 45),
            'is_active' => true,
        ]);

        return view('green-api.instances.create', compact('instance'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'channel' => ['required', Rule::in(array_keys(config('green_api.channels', ['whatsapp' => 'WhatsApp'])))],
            'phone_number' => 'nullable|string|max:32',
            'api_url' => 'required|url|max:255',
            'media_url' => 'nullable|url|max:255',
            'id_instance' => 'required|string|max:64|unique:green_api_instances,id_instance',
            'api_token_instance' => 'required|string|max:500',
            'daily_limit' => 'nullable|integer|min:0|max:100000',
            'min_delay_seconds' => 'nullable|integer|min:0|max:3600',
            'max_delay_seconds' => [
                'nullable',
                'integer',
                'min:0',
                'max:3600',
                function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                    $min = $request->input('min_delay_seconds');
                    if ($min !== null && $min !== '' && $value !== null && $value !== '' && (int) $value < (int) $min) {
                        $fail('The max delay must be greater than or equal to the min delay.');
                    }
                },
            ],
            'notes' => 'nullable|string|max:2000',
            'is_active' => 'nullable|boolean',
            'is_default' => 'nullable|boolean',
        ]);

        $instance = GreenApiInstance::create([
            'user_id' => Auth::id(),
            'name' => $validated['name'],
            'channel' => $validated['channel'],
            'phone_number' => $validated['phone_number'] ?? null,
            'api_url' => rtrim($validated['api_url'], '/'),
            'media_url' => ! empty($validated['media_url']) ? rtrim($validated['media_url'], '/') : null,
            'id_instance' => trim($validated['id_instance']),
            'api_token_instance' => trim($validated['api_token_instance']),
            'webhook_secret' => Str::random(40),
            'daily_limit' => $validated['daily_limit'] ?? null,
            'min_delay_seconds' => $validated['min_delay_seconds'] ?? null,
            'max_delay_seconds' => $validated['max_delay_seconds'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'is_active' => $request->boolean('is_active', true),
            'is_default' => false,
        ]);

        if ($request->boolean('is_default') || ! GreenApiInstance::where('channel', $instance->channel)->where('is_default', true)->exists()) {
            $instance->setAsDefault();
        }

        return redirect()
            ->route('green-api-instances.show', $instance)
            ->with('success', 'GREEN-API instance added. Check status or scan QR code to connect.');
    }

    public function show(GreenApiInstance $greenApiInstance)
    {
        $instance = $greenApiInstance;
        $recentMessages = $instance->inboxMessages()
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        $campaignsCount = $instance->campaigns()->count();

        return view('green-api.instances.show', compact('instance', 'recentMessages', 'campaignsCount'));
    }

    public function edit(GreenApiInstance $greenApiInstance)
    {
        $instance = $greenApiInstance;

        return view('green-api.instances.edit', compact('instance'));
    }

    public function update(Request $request, GreenApiInstance $greenApiInstance)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'channel' => ['required', Rule::in(array_keys(config('green_api.channels', ['whatsapp' => 'WhatsApp'])))],
            'phone_number' => 'nullable|string|max:32',
            'api_url' => 'required|url|max:255',
            'media_url' => 'nullable|url|max:255',
            'id_instance' => ['required', 'string', 'max:64', Rule::unique('green_api_instances', 'id_instance')->ignore($greenApiInstance->id)],
            'api_token_instance' => 'nullable|string|max:500',
            'daily_limit' => 'nullable|integer|min:0|max:100000',
            'min_delay_seconds' => 'nullable|integer|min:0|max:3600',
            'max_delay_seconds' => [
                'nullable',
                'integer',
                'min:0',
                'max:3600',
                function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                    $min = $request->input('min_delay_seconds');
                    if ($min !== null && $min !== '' && $value !== null && $value !== '' && (int) $value < (int) $min) {
                        $fail('The max delay must be greater than or equal to the min delay.');
                    }
                },
            ],
            'notes' => 'nullable|string|max:2000',
            'is_active' => 'nullable|boolean',
            'is_default' => 'nullable|boolean',
        ]);

        $updates = [
            'name' => $validated['name'],
            'channel' => $validated['channel'],
            'phone_number' => $validated['phone_number'] ?? null,
            'api_url' => rtrim($validated['api_url'], '/'),
            'media_url' => ! empty($validated['media_url']) ? rtrim($validated['media_url'], '/') : null,
            'id_instance' => trim($validated['id_instance']),
            'daily_limit' => $validated['daily_limit'] ?? null,
            'min_delay_seconds' => $validated['min_delay_seconds'] ?? null,
            'max_delay_seconds' => $validated['max_delay_seconds'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'is_active' => $request->boolean('is_active'),
        ];

        if (! empty($validated['api_token_instance'])) {
            $updates['api_token_instance'] = trim($validated['api_token_instance']);
        }

        $greenApiInstance->update($updates);

        if ($request->boolean('is_default')) {
            $greenApiInstance->setAsDefault();
        }

        return redirect()
            ->route('green-api-instances.show', $greenApiInstance)
            ->with('success', 'Instance settings updated.');
    }

    public function destroy(GreenApiInstance $greenApiInstance)
    {
        $greenApiInstance->delete();

        return redirect()
            ->route('green-api-instances.index')
            ->with('success', 'GREEN-API instance deleted.');
    }

    public function setDefault(GreenApiInstance $greenApiInstance)
    {
        $greenApiInstance->setAsDefault();

        return back()->with('success', "{$greenApiInstance->name} set as default {$greenApiInstance->channel_label} instance.");
    }

    public function toggleActive(GreenApiInstance $greenApiInstance)
    {
        $greenApiInstance->update(['is_active' => ! $greenApiInstance->is_active]);

        return back()->with('success', $greenApiInstance->is_active ? 'Instance activated.' : 'Instance paused.');
    }

    public function checkStatus(GreenApiInstance $greenApiInstance, GreenApiClient $client)
    {
        try {
            $data = $client->getStateInstance($greenApiInstance);
            $state = (string) ($data['stateInstance'] ?? 'unknown');

            $greenApiInstance->update([
                'status' => $state,
                'status_checked_at' => now(),
            ]);

            if ($state === 'authorized') {
                return back()->with('success', "Instance is connected ({$state}).");
            }

            return back()->with('warning', "Instance state: {$state}.");
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function fetchQr(GreenApiInstance $greenApiInstance, GreenApiClient $client)
    {
        try {
            $data = $client->getQr($greenApiInstance);

            return response()->json([
                'ok' => true,
                'type' => $data['type'] ?? null,
                'message' => $data['message'] ?? null,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 422);
        }
    }

    public function linkPhone(Request $request, GreenApiInstance $greenApiInstance, GreenApiClient $client)
    {
        $validated = $request->validate([
            'phone' => 'required|string|max:32',
        ]);

        try {
            $data = $client->linkWithPhoneNumber($greenApiInstance, $validated['phone']);
            $code = (string) ($data['code'] ?? '');
            $status = (bool) ($data['status'] ?? false);

            if ($status && $code !== '') {
                return back()->with('success', "Pairing code generated: {$code}. Enter it in your {$greenApiInstance->channel_label} app.");
            }

            return back()->with('warning', $data['reason'] ?? 'Could not generate pairing code.');
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function reboot(GreenApiInstance $greenApiInstance, GreenApiClient $client)
    {
        try {
            $client->reboot($greenApiInstance);

            return back()->with('success', 'Reboot signal sent to GREEN-API instance.');
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function logoutInstance(GreenApiInstance $greenApiInstance, GreenApiClient $client)
    {
        try {
            $client->logout($greenApiInstance);
            $greenApiInstance->update([
                'status' => 'notAuthorized',
                'status_checked_at' => now(),
            ]);

            return back()->with('success', 'Logged out from GREEN-API instance.');
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function configureWebhook(GreenApiInstance $greenApiInstance, GreenApiClient $client)
    {
        try {
            $url = $greenApiInstance->webhook_url;
            $client->configureWebhook($greenApiInstance, $url);

            return back()->with('success', 'Webhook URL and event flags synced to GREEN-API.');
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function testSend(Request $request, GreenApiInstance $greenApiInstance, GreenApiClient $client, GreenApiThrottleService $throttle)
    {
        $validated = $request->validate([
            'phone' => 'required|string|max:64',
            'message' => 'required|string|max:4096',
        ]);

        $chatId = PhoneNormalizer::toChatId($validated['phone'], $greenApiInstance->channel);
        if (! $chatId) {
            return back()->with('error', 'Please enter a valid phone number with country code (e.g. +8801712345678).');
        }

        try {
            $response = $client->sendMessage($greenApiInstance, $chatId, $validated['message']);
            $throttle->recordSent($greenApiInstance, 1);
            $idMessage = $response['idMessage'] ?? 'N/A';

            return back()->with('success', "Test message sent to {$chatId} (ID: {$idMessage}).");
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function pollNow(GreenApiInstance $greenApiInstance, GreenApiClient $client, GreenApiWebhookProcessor $processor)
    {
        $max = max(1, (int) config('green_api.poll_max_per_run', 50));
        $processed = 0;

        try {
            for ($i = 0; $i < $max; $i++) {
                $notification = $client->receiveNotification($greenApiInstance, receiveTimeout: 0);
                if (! $notification) {
                    break;
                }

                $processor->process($greenApiInstance, (array) ($notification['body'] ?? []));
                $client->deleteNotification($greenApiInstance, (int) $notification['receiptId']);
                $processed++;
            }

            $greenApiInstance->update(['last_synced_at' => now()]);

            return back()->with('success', "Polled queue: {$processed} new event(s) processed.");
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
