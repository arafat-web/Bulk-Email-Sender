<?php

namespace App\Console\Commands;

use App\Services\UniboxSyncService;
use Illuminate\Console\Command;

class SyncUniboxCommand extends Command
{
    protected $signature = 'email:sync-inbox
        {--account= : Specific EmailAccount ID to sync}
        {--since-days=14 : Lookback window in days for initial sync}
        {--limit=50 : Max messages to fetch per account per sync}';

    protected $description = 'Sync incoming replies, bounces, and warmup signals across all IMAP-configured inboxes';

    public function handle(UniboxSyncService $syncService): int
    {
        $accountId = $this->option('account') ? (int) $this->option('account') : null;
        $sinceDays = max(1, (int) $this->option('since-days'));
        $limit = max(1, (int) $this->option('limit'));

        $result = $syncService->syncAllAccounts($accountId, $sinceDays, $limit);

        $this->info(sprintf(
            'Synced %d account(s): %d messages (%d replies, %d warmups, %d bounces).',
            $result['accounts'],
            $result['synced'],
            $result['replies'],
            $result['warmups'],
            $result['bounces']
        ));

        foreach ($result['errors'] as $error) {
            $this->warn($error);
        }

        return self::SUCCESS;
    }
}
