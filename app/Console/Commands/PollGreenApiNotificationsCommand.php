<?php

namespace App\Console\Commands;

use App\Models\GreenApiInstance;
use App\Services\GreenApi\GreenApiClient;
use App\Services\GreenApi\GreenApiWebhookProcessor;
use Illuminate\Console\Command;
use Throwable;

class PollGreenApiNotificationsCommand extends Command
{
    protected $signature = 'green-api:poll {--instance= : Specific GreenApiInstance ID} {--max= : Max notifications per instance}';

    protected $description = 'Poll incoming messages and delivery statuses from GREEN-API HTTP queue';

    public function handle(GreenApiClient $client, GreenApiWebhookProcessor $processor): int
    {
        $max = max(1, (int) ($this->option('max') ?: config('green_api.poll_max_per_run', 50)));
        $query = GreenApiInstance::active();

        if ($this->option('instance')) {
            $query->where('id', (int) $this->option('instance'));
        }

        $instances = $query->get();

        if ($instances->isEmpty()) {
            $this->info('No active GREEN-API instances found.');

            return self::SUCCESS;
        }

        $totalProcessed = 0;

        foreach ($instances as $instance) {
            $instanceProcessed = 0;
            try {
                for ($i = 0; $i < $max; $i++) {
                    $notification = $client->receiveNotification($instance, receiveTimeout: 0);
                    if (! $notification) {
                        break;
                    }

                    $receiptId = (int) $notification['receiptId'];
                    $body = (array) ($notification['body'] ?? []);

                    $result = $processor->process($instance, $body);
                    $client->deleteNotification($instance, $receiptId);

                    $instanceProcessed++;
                    $totalProcessed++;

                    $this->line("[{$instance->name}] #{$receiptId} {$result['type']} -> {$result['action']}");
                }

                $instance->update(['last_synced_at' => now()]);
                $this->info("Instance '{$instance->name}': processed {$instanceProcessed} notification(s).");
            } catch (Throwable $e) {
                $this->error("Instance '{$instance->name}' failed: {$e->getMessage()}");
            }
        }

        $this->info("Total processed: {$totalProcessed}");

        return self::SUCCESS;
    }
}
