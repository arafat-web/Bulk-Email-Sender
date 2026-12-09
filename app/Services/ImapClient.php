<?php

namespace App\Services;

use App\Models\EmailAccount;
use Carbon\Carbon;

/**
 * Pure-PHP IMAP4rev1 client & RFC 2822 / MIME email parser.
 * Zero ext-imap dependency — works on shared cPanel PHP hosting and VPS alike.
 */
class ImapClient
{
    /** @var resource|null */
    private $socket = null;

    private int $tag = 0;

    /**
     * Connect and authenticate to an EmailAccount's IMAP server.
     *
     * @throws \RuntimeException
     */
    public function connect(EmailAccount $account): void
    {
        if (empty($account->imap_host)) {
            throw new \RuntimeException('IMAP host is not configured.');
        }

        $encryption = $account->imap_encryption ?: 'ssl';
        $port = (int) ($account->imap_port ?: ($encryption === 'ssl' ? 993 : 143));
        $username = (string) ($account->imap_username ?: $account->smtp_username ?: $account->email);
        $password = (string) ($account->imap_password ?: $account->smtp_password);
        $timeout = max(5, (int) config('email_sender.mail_timeout', 30));

        $scheme = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
        $errno = 0;
        $errstr = '';

        $socket = @stream_socket_client("{$scheme}{$account->imap_host}:{$port}", $errno, $errstr, $timeout);
        if (! $socket) {
            throw new \RuntimeException("IMAP connection failed: {$errstr}");
        }

        stream_set_timeout($socket, $timeout);
        $this->socket = $socket;
        $this->tag = 0;

        $greeting = fgets($this->socket, 4096);
        if ($greeting === false || ! str_contains($greeting, '* OK')) {
            $this->disconnect();
            throw new \RuntimeException('Invalid IMAP server greeting.');
        }

        if ($encryption === 'tls') {
            $startTls = $this->command('STARTTLS');
            if (! $startTls['ok'] || ! @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                $this->disconnect();
                throw new \RuntimeException('IMAP STARTTLS negotiation failed.');
            }
        }

        $login = $this->command('LOGIN '.$this->quote($username).' '.$this->quote($password));
        if (! $login['ok']) {
            $this->disconnect();
            throw new \RuntimeException('IMAP authentication failed.');
        }
    }

    public function disconnect(): void
    {
        if (is_resource($this->socket)) {
            try {
                $this->command('LOGOUT');
            } catch (\Throwable $t) {
                // Ignore disconnect errors
            }
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    public function selectFolder(string $folder = 'INBOX'): bool
    {
        $res = $this->command('SELECT '.$this->quote($folder));

        return $res['ok'];
    }

    /**
     * Discover available Spam/Junk folder name if present on this server.
     */
    public function findSpamFolder(): ?string
    {
        $res = $this->command('LIST "" "*"');
        if (! $res['ok']) {
            return null;
        }

        $candidates = [];
        foreach ($res['lines'] as $line) {
            if (preg_match('/^\* LIST \(([^)]*)\) "[^"]*" (?:"([^"]+)"|([^\r\n]+))/i', trim($line), $m)) {
                $attrs = strtolower($m[1]);
                $name = trim($m[2] !== '' ? $m[2] : ($m[3] ?? ''));
                if ($name === '') {
                    continue;
                }
                if (str_contains($attrs, '\\junk') || str_contains($attrs, '\\spam')) {
                    return $name;
                }
                $lowerName = strtolower($name);
                if (in_array($lowerName, ['spam', 'junk', 'junk e-mail', '[gmail]/spam', 'inbox.spam', 'inbox.junk'], true)) {
                    $candidates[] = $name;
                }
            }
        }

        return $candidates[0] ?? null;
    }

    /**
     * Search UIDs newer than $afterUid (or since N days ago on initial sync when $afterUid === 0).
     *
     * @return array<int, int>
     */
    public function searchUidsSince(int $afterUid = 0, int $sinceDays = 14): array
    {
        if ($afterUid > 0) {
            $nextUid = $afterUid + 1;
            $res = $this->command("UID SEARCH UID {$nextUid}:*");
        } else {
            $sinceDate = now()->subDays(max(1, $sinceDays))->format('d-M-Y');
            $res = $this->command("UID SEARCH SINCE {$sinceDate}");
        }

        $uids = [];
        foreach ($res['lines'] as $line) {
            if (preg_match('/^\* SEARCH\s+(.+)$/i', trim($line), $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $id) {
                    if (ctype_digit($id)) {
                        $uid = (int) $id;
                        if ($afterUid === 0 || $uid > $afterUid) {
                            $uids[] = $uid;
                        }
                    }
                }
            }
        }

        sort($uids);

        return array_values(array_unique($uids));
    }

    /**
     * Fetch full raw RFC 822 message by UID without marking it Seen (BODY.PEEK[]).
     *
     * @return array{raw:string, is_seen:bool}
     */
    public function fetchMessageByUid(int $uid): array
    {
        $res = $this->command("UID FETCH {$uid} (FLAGS BODY.PEEK[])");
        $raw = $this->extractFetchedBody($res['lines']);
        $isSeen = false;
        foreach ($res['lines'] as $line) {
            if (stripos($line, 'FLAGS (') !== false && stripos($line, '\\Seen') !== false) {
                $isSeen = true;
                break;
            }
        }

        return ['raw' => $raw, 'is_seen' => $isSeen];
    }

    /**
     * Mark a message as Seen (and optionally Flagged/Starred for positive warmup engagement).
     */
    public function markFlags(int $uid, bool $seen = true, bool $flagged = false): void
    {
        $flags = [];
        if ($seen) {
            $flags[] = '\\Seen';
        }
        if ($flagged) {
            $flags[] = '\\Flagged';
        }
        if (! empty($flags)) {
            $this->command("UID STORE {$uid} +FLAGS (".implode(' ', $flags).')');
        }
    }

    /**
     * Rescue a message from Spam/Junk into INBOX.
     */
    public function moveToInbox(int $uid): bool
    {
        $copy = $this->command("UID COPY {$uid} INBOX");
        if (! $copy['ok']) {
            return false;
        }
        $this->command("UID STORE {$uid} +FLAGS (\\Deleted)");
        $this->command('EXPUNGE');

        return true;
    }

    /**
     * Parse raw RFC 822 / MIME email into structured fields for Unibox & Warmup.
     *
     * @return array{
     *   from_email:string,
     *   from_name:?string,
     *   to_email:string,
     *   subject:string,
     *   message_id:?string,
     *   in_reply_to:?string,
     *   references:?string,
     *   warmup_token:?string,
     *   date:Carbon,
     *   body_text:string,
     *   body_html:?string,
     *   snippet:string,
     *   raw:string
     * }
     */
    public static function parseRawEmail(string $raw): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $raw);
        $parts = explode("\n\n", $normalized, 2);
        $rawHeaders = $parts[0] ?? '';
        $rawBody = $parts[1] ?? '';

        $headers = self::parseHeaders($rawHeaders);

        [$fromName, $fromEmail] = self::parseAddress($headers['from'] ?? '');
        [, $toEmail] = self::parseAddress($headers['to'] ?? '');
        $subject = self::decodeMimeHeader($headers['subject'] ?? '(No Subject)');
        if (trim($subject) === '') {
            $subject = '(No Subject)';
        }

        $messageId = isset($headers['message-id']) ? trim($headers['message-id'], "<> \t\r\n") : null;
        $inReplyTo = isset($headers['in-reply-to']) ? trim($headers['in-reply-to'], "<> \t\r\n") : null;
        $references = isset($headers['references']) ? trim($headers['references']) : null;
        $warmupToken = isset($headers['x-bulkmailer-warmup']) ? trim($headers['x-bulkmailer-warmup']) : null;

        try {
            $date = ! empty($headers['date']) ? Carbon::parse($headers['date']) : now();
        } catch (\Throwable $t) {
            $date = now();
        }

        $contentType = $headers['content-type'] ?? 'text/plain; charset=utf-8';
        $encoding = strtolower(trim($headers['content-transfer-encoding'] ?? '7bit'));

        $extracted = self::extractBodies($rawBody, $contentType, $encoding);
        $bodyText = trim($extracted['text']);
        $bodyHtml = $extracted['html'] !== null ? trim($extracted['html']) : null;

        if ($bodyText === '' && $bodyHtml !== null) {
            $bodyText = trim(html_entity_decode(strip_tags(preg_replace('/<(br|p|div|li)[^>]*>/i', "\n", $bodyHtml) ?? $bodyHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        $snippetSource = preg_replace('/\s+/', ' ', $bodyText) ?? $bodyText;
        $snippet = mb_substr(trim($snippetSource), 0, 220);

        return [
            'from_email' => strtolower($fromEmail),
            'from_name' => $fromName !== '' ? $fromName : null,
            'to_email' => strtolower($toEmail),
            'subject' => $subject,
            'message_id' => $messageId ?: null,
            'in_reply_to' => $inReplyTo ?: null,
            'references' => $references ?: null,
            'warmup_token' => $warmupToken ?: null,
            'date' => $date,
            'body_text' => $bodyText,
            'body_html' => $bodyHtml,
            'snippet' => $snippet,
            'raw' => $raw,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function parseHeaders(string $rawHeaders): array
    {
        $unfolded = preg_replace("/\n[ \t]+/", ' ', $rawHeaders) ?? $rawHeaders;
        $headers = [];

        foreach (explode("\n", $unfolded) as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $pos)));
            $val = trim(substr($line, $pos + 1));
            if ($name !== '' && ! isset($headers[$name])) {
                $headers[$name] = $val;
            }
        }

        return $headers;
    }

    /**
     * @return array{0:string, 1:string}
     */
    private static function parseAddress(string $headerValue): array
    {
        $decoded = self::decodeMimeHeader($headerValue);
        if (preg_match('/^(.*?)<([^>]+@[^>]+)>/', $decoded, $m)) {
            $name = trim($m[1], " \t\"'");
            $email = trim($m[2]);

            return [$name, $email];
        }
        if (preg_match('/([a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,})/', $decoded, $m)) {
            return ['', trim($m[1])];
        }

        return ['', trim($decoded)];
    }

    /**
     * Decode RFC 2047 MIME encoded-word headers (e.g. =?UTF-8?B?...?= or =?UTF-8?Q?...?=).
     */
    public static function decodeMimeHeader(string $value): string
    {
        if (! str_contains($value, '=?')) {
            return $value;
        }

        if (function_exists('mb_decode_mimeheader')) {
            try {
                $decoded = @mb_decode_mimeheader($value);
                if (is_string($decoded) && $decoded !== '') {
                    return $decoded;
                }
            } catch (\Throwable $t) {
                // Fall back to regex decoder
            }
        }

        return preg_replace_callback('/=\?([^?]+)\?([BQ])\?([^?]*)\?=/i', function ($m) {
            $charset = strtoupper($m[1]);
            $mode = strtoupper($m[2]);
            $data = $m[3];
            $raw = $mode === 'B'
                ? (string) base64_decode($data, true)
                : quoted_printable_decode(str_replace('_', ' ', $data));

            if ($charset !== 'UTF-8' && function_exists('mb_convert_encoding')) {
                $raw = @mb_convert_encoding($raw, 'UTF-8', $charset) ?: $raw;
            }

            return $raw;
        }, $value) ?? $value;
    }

    /**
     * @return array{text:string, html:?string}
     */
    private static function extractBodies(string $body, string $contentType, string $encoding): array
    {
        $lowerType = strtolower($contentType);

        if (str_contains($lowerType, 'multipart/') && preg_match('/boundary=(?:"([^"]+)"|([^\s;]+))/i', $contentType, $m)) {
            $boundary = $m[1] !== '' ? $m[1] : $m[2];
            $segments = explode('--'.$boundary, $body);
            $text = '';
            $html = null;

            foreach ($segments as $segment) {
                $trimmed = ltrim($segment, "\n");
                if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                    continue;
                }
                $subParts = explode("\n\n", $trimmed, 2);
                $subHeaders = self::parseHeaders($subParts[0] ?? '');
                $subBody = $subParts[1] ?? '';
                $subType = $subHeaders['content-type'] ?? 'text/plain';
                $subEnc = strtolower(trim($subHeaders['content-transfer-encoding'] ?? '7bit'));
                $subDisposition = strtolower($subHeaders['content-disposition'] ?? '');

                if (str_contains($subDisposition, 'attachment')) {
                    continue;
                }

                $nested = self::extractBodies($subBody, $subType, $subEnc);
                if ($text === '' && $nested['text'] !== '') {
                    $text = $nested['text'];
                }
                if ($html === null && $nested['html'] !== null) {
                    $html = $nested['html'];
                }
            }

            return ['text' => $text, 'html' => $html];
        }

        $decoded = self::decodeBodyContent($body, $encoding);

        if (preg_match('/charset=(?:"([^"]+)"|([^\s;]+))/i', $contentType, $cm)) {
            $charset = strtoupper($cm[1] !== '' ? $cm[1] : $cm[2]);
            if ($charset !== 'UTF-8' && $charset !== 'US-ASCII' && function_exists('mb_convert_encoding')) {
                $converted = @mb_convert_encoding($decoded, 'UTF-8', $charset);
                if (is_string($converted) && $converted !== '') {
                    $decoded = $converted;
                }
            }
        }

        if (str_contains($lowerType, 'text/html')) {
            return ['text' => '', 'html' => $decoded];
        }

        if (str_contains($lowerType, 'text/plain') || $lowerType === '') {
            return ['text' => $decoded, 'html' => null];
        }

        return ['text' => '', 'html' => null];
    }

    private static function decodeBodyContent(string $body, string $encoding): string
    {
        return match ($encoding) {
            'base64' => (string) base64_decode(preg_replace('/\s+/', '', $body) ?? $body, true),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
    }

    /**
     * @return array{ok:bool, lines:array<int, string>}
     */
    private function command(string $command): array
    {
        if (! is_resource($this->socket)) {
            return ['ok' => false, 'lines' => []];
        }

        $tag = 'U'.(++$this->tag);
        @fwrite($this->socket, "{$tag} {$command}\r\n");

        $lines = [];
        $ok = false;

        while (($line = fgets($this->socket, 16384)) !== false) {
            if (str_starts_with($line, "{$tag} ")) {
                $ok = str_starts_with($line, "{$tag} OK");
                break;
            }
            $lines[] = $line;
            if (count($lines) > 25000) {
                break;
            }
        }

        return ['ok' => $ok, 'lines' => $lines];
    }

    private function quote(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function extractFetchedBody(array $lines): string
    {
        $raw = implode('', $lines);
        $raw = preg_replace('/^\* \d+ FETCH[^\r\n]*\r?\n/', '', $raw) ?? $raw;
        $raw = preg_replace('/\)\r?\n$/', '', $raw) ?? $raw;

        return trim($raw);
    }
}
