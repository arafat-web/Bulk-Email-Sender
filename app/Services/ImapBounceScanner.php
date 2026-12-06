<?php

namespace App\Services;

use App\Models\CampaignRecipient;
use App\Models\EmailAccount;
use Illuminate\Support\Facades\Log;

/**
 * Pure-PHP IMAP bounce/DSN scanner (no ext-imap required).
 * Reads delivery failure reports (RFC 3464 DSN / X-Failed-Recipients)
 * from configured EmailAccount mailboxes and updates CampaignRecipient
 * + EmailContact statuses to `bounced`.
 */
class ImapBounceScanner
{
    /**
     * Scan one EmailAccount's IMAP inbox for bounce reports.
     *
     * @return array{scanned:int, bounces_recorded:int, errors:array<int, string>}
     */
    public function scanAccount(EmailAccount $account, int $sinceDays = 7): array
    {
        if (empty($account->imap_host)) {
            return ['scanned' => 0, 'bounces_recorded' => 0, 'errors' => ['IMAP host is not configured.']];
        }

        $port = (int) ($account->imap_port ?: ($account->imap_encryption === 'ssl' ? 993 : 143));
        $encryption = $account->imap_encryption ?: 'ssl';
        $username = (string) ($account->imap_username ?: $account->smtp_username ?: $account->email);
        $password = (string) ($account->imap_password ?: $account->smtp_password);
        $timeout = max(5, (int) config('email_sender.mail_timeout', 30));

        $scheme = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client("{$scheme}{$account->imap_host}:{$port}", $errno, $errstr, $timeout);
        if (! $socket) {
            return ['scanned' => 0, 'bounces_recorded' => 0, 'errors' => ["IMAP connection failed: {$errstr}"]];
        }

        stream_set_timeout($socket, $timeout);
        $tag = 0;
        $scanned = 0;
        $recorded = 0;

        try {
            $greeting = fgets($socket, 2048);
            if ($greeting === false || ! str_contains($greeting, '* OK')) {
                return ['scanned' => 0, 'bounces_recorded' => 0, 'errors' => ['Invalid IMAP greeting']];
            }

            if ($encryption === 'tls') {
                $startTls = $this->imapCommand($socket, ++$tag, 'STARTTLS');
                if (! $startTls['ok'] || ! @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    return ['scanned' => 0, 'bounces_recorded' => 0, 'errors' => ['IMAP STARTTLS negotiation failed']];
                }
            }

            $login = $this->imapCommand(
                $socket,
                ++$tag,
                'LOGIN '.$this->quoteImapString($username).' '.$this->quoteImapString($password)
            );
            if (! $login['ok']) {
                return ['scanned' => 0, 'bounces_recorded' => 0, 'errors' => ['IMAP authentication failed']];
            }

            $select = $this->imapCommand($socket, ++$tag, 'SELECT INBOX');
            if (! $select['ok']) {
                return ['scanned' => 0, 'bounces_recorded' => 0, 'errors' => ['Cannot select INBOX']];
            }

            $sinceDate = now()->subDays(max(1, $sinceDays))->format('d-M-Y');
            $search = $this->imapCommand($socket, ++$tag, "SEARCH UNSEEN SINCE {$sinceDate}");
            $uids = $this->parseSearchIds($search['lines']);

            foreach (array_slice($uids, 0, 200) as $msgId) {
                $fetch = $this->imapCommand($socket, ++$tag, "FETCH {$msgId} (BODY.PEEK[])");
                $scanned++;
                $raw = $this->extractFetchedBody($fetch['lines']);
                if ($raw === '') {
                    continue;
                }

                $parsed = $this->parseBounceMessage($raw);
                if ($parsed !== null && $this->recordBounce($parsed)) {
                    $recorded++;
                    // Mark bounce message as Seen so future scans don't re-process it
                    $this->imapCommand($socket, ++$tag, "STORE {$msgId} +FLAGS (\\Seen)");
                }
            }

            $this->imapCommand($socket, ++$tag, 'LOGOUT');

            return ['scanned' => $scanned, 'bounces_recorded' => $recorded, 'errors' => []];
        } catch (\Throwable $t) {
            Log::warning('IMAP bounce scan error', ['account_id' => $account->id, 'error' => $t->getMessage()]);

            return ['scanned' => $scanned, 'bounces_recorded' => $recorded, 'errors' => [$t->getMessage()]];
        } finally {
            @fclose($socket);
        }
    }

    /**
     * Parse raw RFC 822 / RFC 3464 DSN bounce message.
     *
     * @return array{email:string, message_id:?string, diagnostic:string, is_hard:bool}|null
     */
    public function parseBounceMessage(string $rawMessage): ?array
    {
        $lower = strtolower($rawMessage);
        $isDsn = str_contains($lower, 'report-type=delivery-status')
            || str_contains($lower, 'delivery-status')
            || str_contains($lower, 'x-failed-recipients:')
            || str_contains($lower, 'mailer-daemon')
            || str_contains($lower, 'undelivered mail returned')
            || str_contains($lower, 'delivery status notification');

        if (! $isDsn) {
            return null;
        }

        // Unfold RFC 2822 folded header lines
        $unfolded = preg_replace("/\r?\n[ \t]+/", ' ', $rawMessage) ?? $rawMessage;

        $email = null;
        if (preg_match('/^Final-Recipient:\s*(?:rfc822;)?\s*<?([a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,})>?/im', $unfolded, $m)) {
            $email = strtolower(trim($m[1]));
        } elseif (preg_match('/^X-Failed-Recipients:\s*<?([a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,})>?/im', $unfolded, $m)) {
            $email = strtolower(trim($m[1]));
        } elseif (preg_match('/^Original-Recipient:\s*(?:rfc822;)?\s*<?([a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,})>?/im', $unfolded, $m)) {
            $email = strtolower(trim($m[1]));
        }

        if (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $messageId = null;
        if (preg_match('/^(?:Original-Message-ID|In-Reply-To):\s*<?([^>\r\n]+)>?/im', $unfolded, $m)) {
            $messageId = trim($m[1]);
        }

        $statusCode = null;
        if (preg_match('/^Status:\s*([245]\.\d+\.\d+)/im', $unfolded, $m)) {
            $statusCode = $m[1];
        }

        $diagnostic = '';
        if (preg_match('/^Diagnostic-Code:\s*(?:smtp;)?\s*(.+)$/im', $unfolded, $m)) {
            $diagnostic = trim($m[1]);
        }

        $summary = trim(($statusCode ? "[{$statusCode}] " : '').($diagnostic ?: 'Bounced by recipient mail server'));
        $isHard = ($statusCode && str_starts_with($statusCode, '5.'))
            || DeliveryTracker::isRecipientHardBounce($summary);

        return [
            'email' => $email,
            'message_id' => $messageId,
            'diagnostic' => mb_substr($summary, 0, 1000),
            'is_hard' => $isHard,
        ];
    }

    /**
     * Apply a parsed bounce to CampaignRecipient + EmailContact.
     *
     * @param  array{email:string, message_id:?string, diagnostic:string, is_hard:bool}  $parsed
     */
    public function recordBounce(array $parsed): bool
    {
        $email = strtolower(trim($parsed['email']));
        $recipient = null;

        if (! empty($parsed['message_id'])) {
            $recipient = CampaignRecipient::where('message_id', $parsed['message_id'])
                ->where('email', $email)
                ->first();
        }

        if (! $recipient) {
            $recipient = CampaignRecipient::where('email', $email)
                ->whereIn('status', [CampaignRecipient::STATUS_SENT, CampaignRecipient::STATUS_QUEUED])
                ->latest('id')
                ->first();
        }

        if ($parsed['is_hard']) {
            DeliveryTracker::markContactBounced($email);
        }

        if (! $recipient) {
            return $parsed['is_hard'];
        }

        DeliveryTracker::recordOutcome(
            (int) $recipient->campaign_id,
            $email,
            CampaignRecipient::STATUS_BOUNCED,
            $parsed['diagnostic']
        );

        return true;
    }

    /**
     * @return array{ok:bool, lines:array<int, string>}
     */
    private function imapCommand($socket, int $tag, string $command): array
    {
        $prefix = "A{$tag}";
        fwrite($socket, "{$prefix} {$command}\r\n");

        $lines = [];
        $ok = false;
        while (! feof($socket)) {
            $line = fgets($socket, 8192);
            if ($line === false) {
                break;
            }
            $lines[] = $line;
            if (str_starts_with($line, "{$prefix} OK")) {
                $ok = true;
                break;
            }
            if (str_starts_with($line, "{$prefix} NO") || str_starts_with($line, "{$prefix} BAD")) {
                break;
            }
        }

        return ['ok' => $ok, 'lines' => $lines];
    }

    private function quoteImapString(string $value): string
    {
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);

        return '"'.$escaped.'"';
    }

    /**
     * @param  array<int, string>  $lines
     * @return array<int, string>
     */
    private function parseSearchIds(array $lines): array
    {
        foreach ($lines as $line) {
            if (preg_match('/^\*\s+SEARCH\s+(.+)$/i', trim($line), $m)) {
                return array_values(array_filter(preg_split('/\s+/', trim($m[1])) ?: [], 'ctype_digit'));
            }
        }

        return [];
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function extractFetchedBody(array $lines): string
    {
        if (count($lines) <= 2) {
            return '';
        }

        // Strip IMAP FETCH wrapper first line and closing ")" + tagged OK line
        $bodyLines = array_slice($lines, 1);
        while (! empty($bodyLines)) {
            $last = trim((string) end($bodyLines));
            if ($last === ')' || preg_match('/^A\d+\s+OK/i', $last)) {
                array_pop($bodyLines);
            } else {
                break;
            }
        }

        return implode('', $bodyLines);
    }
}
