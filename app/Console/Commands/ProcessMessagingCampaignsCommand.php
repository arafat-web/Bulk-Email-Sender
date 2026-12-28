<?php

namespace App\Console\Commands;

use App\Jobs\SendGreenApiMessageJob;
use App\Models\GreenApiInstance;
use App\Models\MessagingCampaign;
use App\Services\GreenApi\GreenApiThrottleService;
use Illuminate\Console\Command;

class ProcessMessagingCampaignsCommand extends Command
{
    protected $signature = 'messaging:process-campaigns';

    protected $description = 'Dispatch due scheduled GREEN-API messaging campaigns and finalize completed ones';

    public function handle(GreenApiThrottleService $throttle): int
    {
        // 1. Dispatch due scheduled campaigns
        $due = MessagingCampaign::where('status', 'scheduled')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            ->get();

        foreach ($due as $campaign) {
            $instance = $campaign->instance ?? GreenApiInstance::getDefault($campaign->channel);
            $cumulativeDelay = 0;

            $recipients = $campaign->recipients()
                ->where('status', 'pending')
                ->orderBy('id')
                ->get();

            foreach ($recipients as $recipient) {
                if ($instance) {
                    $cumulativeDelay += $throttle->nextDelaySeconds($instance);
                }
                $recipient->update(['status' => 'queued', 'queued_at' => now()]);
                $job = new SendGreenApiMessageJob($recipient->id);
                if ($cumulativeDelay > 0) {
                    $job->delay(now()->addSeconds($cumulativeDelay));
                }
                dispatch($job);
            }

            $campaign->update([
                'status' => $recipients->isEmpty() ? 'completed' : 'queued',
                'started_at' => now(),
            ]);
            $campaign->recalculateCounters(finalizeIfComplete: true);

            $this->info("Dispatched scheduled campaign #{$campaign->id} ({$recipients->count()} recipients).");
        }

        // 2. Finalize any stuck queued/processing campaigns whose pending count is 0
        $active = MessagingCampaign::whereIn('status', ['queued', 'processing'])->get();
        foreach ($active as $campaign) {
            $campaign->recalculateCounters(finalizeIfComplete: true);
        }

        return self::SUCCESS;
    }
}
