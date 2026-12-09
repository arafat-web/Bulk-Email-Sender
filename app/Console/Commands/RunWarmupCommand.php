<?php

namespace App\Console\Commands;

use App\Services\WarmupService;
use Illuminate\Console\Command;

class RunWarmupCommand extends Command
{
    protected $signature = 'email:run-warmup {--account= : Optional specific EmailAccount ID} {--max-per-tick=5 : Max warmup emails to queue per account in one run}';

    protected $description = 'Run automated peer-to-peer email warmup exchanges for fresh inboxes';

    public function handle(WarmupService $warmupService): int
    {
        $accountId = $this->option('account') ? (int) $this->option('account') : null;
        $maxPerTick = max(1, (int) $this->option('max-per-tick'));

        $result = $warmupService->runWarmupCycle($accountId, $maxPerTick);

        $this->info($result['message']);

        return self::SUCCESS;
    }
}
