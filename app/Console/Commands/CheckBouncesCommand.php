<?php

namespace App\Console\Commands;

use App\Models\EmailAccount;
use App\Services\ImapBounceScanner;
use Illuminate\Console\Command;

class CheckBouncesCommand extends Command
{
    protected $signature = 'email:check-bounces {--account= : Specific EmailAccount ID} {--since-days=7 : Scan unseen messages from last N days}';

    protected $description = 'Scan configured IMAP inboxes for delivery bounce reports (DSN)';

    public function handle(ImapBounceScanner $scanner): int
    {
        $query = EmailAccount::active()->whereNotNull('imap_host')->where('imap_host', '!=', '');
        if ($this->option('account')) {
            $query->where('id', (int) $this->option('account'));
        }

        $accounts = $query->get();
        if ($accounts->isEmpty()) {
            $this->info('No active email accounts have IMAP bounce monitoring configured.');

            return self::SUCCESS;
        }

        $sinceDays = max(1, (int) $this->option('since-days'));
        $totalBounces = 0;

        foreach ($accounts as $account) {
            $res = $scanner->scanAccount($account, $sinceDays);
            $totalBounces += $res['bounces_recorded'];

            if (! empty($res['errors'])) {
                $this->warn("Account #{$account->id} ({$account->email}): ".implode('; ', $res['errors']));
            } else {
                $this->info("Account #{$account->id} ({$account->email}): scanned {$res['scanned']}, bounces recorded {$res['bounces_recorded']}.");
            }
        }

        $this->info("Done. Total bounces recorded: {$totalBounces}");

        return self::SUCCESS;
    }
}
