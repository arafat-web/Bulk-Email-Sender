<?php

namespace App\Services;

use App\Models\CampaignRecipient;
use App\Models\EmailAccount;
use App\Models\EmailContact;
use App\Models\InboxMessage;
use Illuminate\Support\Facades\Log;

/**
 * Syncs incoming emails across all connected IMAP accounts (scales to 50+ inboxes via incremental UID cursor),
 * routes bounce DSNs to ImapBounceScanner, handles peer-to-peer Warmup engagement/auto-replies,
 * and stores real prospect replies in `inbox_messages` for the Unibox.
 */
class UniboxSyncService
{
    public function __construct(
        private readonly ImapClient $imap,
        private readonly ImapBounceScanner $bounceScanner,
        private readonly WarmupService $warmupService,
    ) {}

    /**
     * Sync all active IMAP-configured EmailAccounts.
     *
     * @return array{accounts:int, synced:int, replies:int, warmups:int, bounces:int, errors:array<int, string>}
     */
    public function syncAllAccounts(?int $onlyAccountId = null, int $sinceDays = 14, int $maxPerAccount = 50): array
    {
        $query = EmailAccount::active()
            ->whereNotNull('imap_host')
            ->where('imap_host', '!=', '');

        if ($onlyAccountId !== null) {
            $query->where('id', $onlyAccountId);
        }

        $accounts = $query->orderBy('last_imap_synced_at')->get();

        $summary = [
            'accounts' => $accounts->count(),
            'synced' => 0,
            'replies' => 0,
            'warmups' => 0,
            'bounces' => 0,
            'errors' => [],
        ];

        foreach ($accounts as $account) {
            $res = $this->syncAccount($account, $sinceDays, $maxPerAccount);
            $summary['synced'] += $res['synced'];
            $summary['replies'] += $res['replies'];
            $summary['warmups'] += $res['warmups'];
            $summary['bounces'] += $res['bounces'];
            foreach ($res['errors'] as $err) {
                $summary['errors'][] = "{$account->email}: {$err}";
            }
        }

        return $summary;
    }

    /**
     * Sync one EmailAccount incrementally using `last_imap_uid`.
     *
     * @return array{synced:int, replies:int, warmups:int, bounces:int, errors:array<int, string>}
     */
    public function syncAccount(EmailAccount $account, int $sinceDays = 14, int $maxMessages = 50): array
    {
        $stats = ['synced' => 0, 'replies' => 0, 'warmups' => 0, 'bounces' => 0, 'errors' => []];

        if (! $account->hasImapConfigured()) {
            $stats['errors'][] = 'IMAP host is not configured.';

            return $stats;
        }

        try {
            $this->imap->connect($account);

            if (! $this->imap->selectFolder('INBOX')) {
                $stats['errors'][] = 'Unable to select INBOX.';

                return $stats;
            }

            $lastUid = (int) ($account->last_imap_uid ?? 0);
            $uids = $this->imap->searchUidsSince($lastUid, $sinceDays);
            $highestUid = $lastUid;

            foreach (array_slice($uids, 0, max(1, $maxMessages)) as $uid) {
                $fetched = $this->imap->fetchMessageByUid($uid);
                $highestUid = max($highestUid, $uid);

                if ($fetched['raw'] === '') {
                    continue;
                }

                $parsed = ImapClient::parseRawEmail($fetched['raw']);
                $msg = $this->ingestParsedEmail(
                    account: $account,
                    parsed: $parsed,
                    imapUid: $uid,
                    folder: 'INBOX',
                    isSeen: $fetched['is_seen'],
                    movedFromSpam: false
                );

                $stats['synced']++;

                if ($msg->is_bounce) {
                    $stats['bounces']++;
                    $this->imap->markFlags($uid, seen: true, flagged: false);
                } elseif ($msg->is_warmup) {
                    $stats['warmups']++;
                    // Positive engagement signal for warmup emails: mark Read + Starred
                    $this->imap->markFlags($uid, seen: true, flagged: true);
                } else {
                    $stats['replies']++;
                }
            }

            // If warmup is enabled, also check Spam/Junk folder to rescue warmup emails into INBOX
            if ($account->warmup_enabled) {
                $this->rescueWarmupsFromSpam($account, $stats);
            }

            $account->update([
                'last_imap_uid' => $highestUid,
                'last_imap_synced_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Unibox IMAP sync error', [
                'account_id' => $account->id,
                'email' => $account->email,
                'error' => $e->getMessage(),
            ]);
            $stats['errors'][] = $e->getMessage();
        } finally {
            $this->imap->disconnect();
        }

        return $stats;
    }

    /**
     * Classify, link, and persist a parsed email into `inbox_messages`.
     * Public so unit/feature tests can exercise full ingestion without live IMAP sockets.
     *
     * @param  array<string, mixed>  $parsed
     */
    public function ingestParsedEmail(
        EmailAccount $account,
        array $parsed,
        ?int $imapUid = null,
        string $folder = 'INBOX',
        bool $isSeen = false,
        bool $movedFromSpam = false
    ): InboxMessage {
        // Avoid duplicates by UID or Message-ID
        if ($imapUid !== null) {
            $existing = InboxMessage::where('email_account_id', $account->id)
                ->where('folder', $folder)
                ->where('imap_uid', $imapUid)
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        $messageId = $parsed['message_id'] ?? null;
        if ($messageId) {
            $existingByMid = InboxMessage::where('email_account_id', $account->id)
                ->where('message_id', $messageId)
                ->first();
            if ($existingByMid) {
                return $existingByMid;
            }
        }

        // 1) Detect bounces
        $isBounce = false;
        if (! empty($parsed['raw'])) {
            $bounce = $this->bounceScanner->parseBounceMessage((string) $parsed['raw']);
            if ($bounce !== null) {
                $isBounce = true;
                $this->bounceScanner->recordBounce($bounce);
            }
        }

        // 2) Detect & process warmup emails (triggers auto-reply per warmup_reply_rate)
        $isWarmup = ! $isBounce && $this->warmupService->handleIncomingWarmup($account, $parsed, $movedFromSpam);

        // 3) Auto-link contact & campaign for real inbound replies
        $fromEmail = strtolower(trim((string) ($parsed['from_email'] ?? '')));
        $toEmail = strtolower(trim((string) ($parsed['to_email'] ?: $account->email)));
        $inReplyTo = $parsed['in_reply_to'] ?? null;

        $contact = $fromEmail !== '' ? EmailContact::where('email', $fromEmail)->first() : null;
        $campaignId = $this->resolveCampaignId($fromEmail, $inReplyTo);

        // 4) Compute thread key (prefer existing thread matched via In-Reply-To)
        $threadKey = null;
        if ($inReplyTo) {
            $parent = InboxMessage::where('email_account_id', $account->id)
                ->where('message_id', $inReplyTo)
                ->first();
            if ($parent) {
                $threadKey = $parent->thread_key;
            }
        }
        if (! $threadKey) {
            $threadKey = InboxMessage::buildThreadKey(
                (string) ($parsed['subject'] ?? '(No Subject)'),
                $fromEmail !== '' ? $fromEmail : 'unknown',
                $account->email
            );
        }

        return InboxMessage::create([
            'email_account_id' => $account->id,
            'campaign_id' => $campaignId,
            'contact_id' => $contact?->id,
            'imap_uid' => $imapUid,
            'folder' => $folder,
            'direction' => 'inbound',
            'message_id' => $messageId,
            'in_reply_to' => $inReplyTo,
            'thread_key' => $threadKey,
            'from_email' => $fromEmail !== '' ? $fromEmail : 'unknown@invalid',
            'from_name' => $parsed['from_name'] ?? null,
            'to_email' => $toEmail,
            'subject' => mb_substr((string) ($parsed['subject'] ?? '(No Subject)'), 0, 500),
            'body_text' => (string) ($parsed['body_text'] ?? ''),
            'body_html' => $parsed['body_html'] ?? null,
            'snippet' => mb_substr((string) ($parsed['snippet'] ?? ''), 0, 255),
            'is_read' => $isSeen || $isBounce || $isWarmup,
            'is_starred' => false,
            'is_archived' => false,
            'is_warmup' => $isWarmup,
            'is_bounce' => $isBounce,
            'received_at' => $parsed['date'] ?? now(),
        ]);
    }

    private function resolveCampaignId(string $fromEmail, ?string $inReplyTo): ?int
    {
        if ($inReplyTo) {
            $recipient = CampaignRecipient::where('message_id', $inReplyTo)->first();
            if ($recipient) {
                return (int) $recipient->campaign_id;
            }
        }

        if ($fromEmail !== '') {
            $recipient = CampaignRecipient::where('email', $fromEmail)
                ->where('status', 'sent')
                ->latest('sent_at')
                ->first();
            if ($recipient) {
                return (int) $recipient->campaign_id;
            }
        }

        return null;
    }

    /**
     * Scan Spam/Junk folder for warmup messages and rescue them to INBOX.
     *
     * @param  array<string, mixed>  $stats
     */
    private function rescueWarmupsFromSpam(EmailAccount $account, array &$stats): void
    {
        $spamFolder = $this->imap->findSpamFolder();
        if (! $spamFolder || ! $this->imap->selectFolder($spamFolder)) {
            return;
        }

        $uids = $this->imap->searchUidsSince(0, 3);
        foreach (array_slice($uids, 0, 20) as $uid) {
            $fetched = $this->imap->fetchMessageByUid($uid);
            if ($fetched['raw'] === '') {
                continue;
            }

            $parsed = ImapClient::parseRawEmail($fetched['raw']);
            if ($this->warmupService->handleIncomingWarmup($account, $parsed, movedFromSpam: true)) {
                $this->imap->markFlags($uid, seen: true, flagged: true);
                $this->imap->moveToInbox($uid);
                $stats['warmups']++;
            }
        }
    }
}
