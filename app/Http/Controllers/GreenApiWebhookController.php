<?php

namespace App\Http\Controllers;

use App\Models\GreenApiInstance;
use App\Services\GreenApi\GreenApiWebhookProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class GreenApiWebhookController extends Controller
{
    public function handle(
        Request $request,
        GreenApiInstance $instance,
        string $secret,
        GreenApiWebhookProcessor $processor
    ) {
        $expectedSecret = (string) $instance->webhook_secret;
        $globalSecret = (string) config('green_api.webhook_secret', '');

        $valid = ($expectedSecret !== '' && hash_equals($expectedSecret, $secret))
            || ($globalSecret !== '' && hash_equals($globalSecret, $secret));

        if (! $valid) {
            return response()->json(['ok' => false, 'error' => 'Invalid webhook secret.'], 403);
        }

        $payload = $request->json()->all();
        if (empty($payload)) {
            $payload = $request->all();
        }

        try {
            $result = $processor->process($instance, $payload);
            $instance->update(['last_synced_at' => now()]);

            return response()->json(['ok' => true, 'result' => $result], 200);
        } catch (Throwable $e) {
            Log::error('GREEN-API webhook processing failed', [
                'instance_id' => $instance->id,
                'error' => $e->getMessage(),
            ]);

            // Return 200 so GREEN-API doesn't stall the entire webhook queue on a bad payload
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 200);
        }
    }
}
