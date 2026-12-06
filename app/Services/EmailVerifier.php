<?php

namespace App\Services;

use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\RFCValidation;
use Illuminate\Support\Str;

/**
 * Multi-layer email verification service:
 *  1. Strict RFC syntax & length normalization
 *  2. Disposable domain & common domain typo checks
 *  3. DNS MX (RFC 7505 Null-MX aware) with A/AAAA fallback + per-domain cache
 *  4. Optional SMTP RCPT TO mailbox probe with catch-all detection
 */
class EmailVerifier
{
    /** @var array<string, array{has_mx:bool, hosts:array<int, string>, reason:?string}> */
    private array $dnsCache = [];

    /**
     * Common throwaway / disposable email providers.
     *
     * @var array<int, string>
     */
    public const DISPOSABLE_DOMAINS = [
        '10minutemail.com', '10minutemail.net', '20minutemail.com', 'burnermail.io',
        'discard.email', 'dispostable.com', 'emailondeck.com', 'fakeinbox.com',
        'getnada.com', 'guerrillamail.biz', 'guerrillamail.com', 'guerrillamail.de',
        'guerrillamail.info', 'guerrillamail.net', 'guerrillamail.org', 'harakirimail.com',
        'inboxbear.com', 'incognitomail.org', 'jetable.org', 'mailcatch.com',
        'maildrop.cc', 'mailinator.com', 'mailinator.net', 'mailnesia.com',
        'mailsac.com', 'mintemail.com', 'mohmal.com', 'mytemp.email', 'sharklasers.com',
        'spam4.me', 'spamgourmet.com', 'temp-mail.io', 'temp-mail.org', 'tempmail.com',
        'tempmail.net', 'tempmailo.com', 'tempinbox.com', 'throwawaymail.com',
        'trashmail.com', 'trashmail.net', 'yopmail.com', 'yopmail.fr', 'yopmail.net',
    ];

    /**
     * Frequent domain typos -> suggested correction.
     *
     * @var array<string, string>
     */
    public const TYPO_SUGGESTIONS = [
        'gamil.com' => 'gmail.com',
        'gmial.com' => 'gmail.com',
        'gmai.com' => 'gmail.com',
        'gmail.co' => 'gmail.com',
        'gmail.cm' => 'gmail.com',
        'gnail.com' => 'gmail.com',
        'yaho.com' => 'yahoo.com',
        'yahooo.com' => 'yahoo.com',
        'yhoo.com' => 'yahoo.com',
        'hotmal.com' => 'hotmail.com',
        'hotmai.com' => 'hotmail.com',
        'hotmial.com' => 'hotmail.com',
        'outlok.com' => 'outlook.com',
        'outloo.com' => 'outlook.com',
        'icloud.cm' => 'icloud.com',
    ];

    /**
     * @var callable|null fn(string $asciiDomain): array{has_mx:bool, hosts:array<int, string>, reason:?string}
     */
    private $dnsResolver;

    /**
     * @var callable|null fn(string $host, string $email, string $fromEmail): array{status:string, code:?int, message:string}
     */
    private $smtpProber;

    public function __construct(?callable $dnsResolver = null, ?callable $smtpProber = null)
    {
        $this->dnsResolver = $dnsResolver;
        $this->smtpProber = $smtpProber;
    }

    /**
     * Verify a single email address across enabled layers.
     *
     * @return array{
     *   email: string,
     *   valid: bool,
     *   status: string,
     *   exists: bool|string,
     *   checks: array{syntax:bool, disposable:bool, mx:?bool, smtp:?string},
     *   reason: ?string,
     *   suggestion: ?string
     * }
     */
    public function verify(string $rawEmail, bool $checkDns = true, bool $checkSmtp = false): array
    {
        $email = strtolower(trim($rawEmail));
        $checks = [
            'syntax' => false,
            'disposable' => false,
            'mx' => null,
            'smtp' => null,
        ];

        // 1. Syntax & RFC check
        if (! $this->hasValidSyntax($email)) {
            return $this->result($email, false, 'invalid', false, $checks, 'Invalid email format');
        }
        $checks['syntax'] = true;

        [$local, $domain] = explode('@', $email, 2);
        $suggestion = self::TYPO_SUGGESTIONS[$domain] ?? null;

        // 2. Disposable domain check
        $isDisposable = $this->isDisposableDomain($domain);
        $checks['disposable'] = $isDisposable;
        if ($isDisposable && config('email_sender.block_disposable_emails', true)) {
            return $this->result($email, false, 'invalid', false, $checks, 'Disposable/temporary email domain', $suggestion);
        }

        // 3. DNS / MX check
        $mxHosts = [];
        if ($checkDns && config('email_sender.verify_dns_mx', true)) {
            $dns = $this->resolveDomainMx($domain);
            $checks['mx'] = $dns['has_mx'];
            $mxHosts = $dns['hosts'];

            if (! $dns['has_mx']) {
                return $this->result($email, false, 'invalid', false, $checks, $dns['reason'] ?? 'Domain has no MX/mail server', $suggestion);
            }
        }

        // 4. Optional SMTP RCPT TO probe (requires MX host)
        if ($checkSmtp && ! empty($mxHosts)) {
            $probe = $this->probeMailbox($mxHosts[0], $email, $domain);
            $checks['smtp'] = $probe['status'];

            if ($probe['status'] === 'undeliverable') {
                return $this->result($email, false, 'invalid', false, $checks, $probe['reason'], $suggestion);
            }

            if ($probe['status'] === 'catch_all') {
                return $this->result(
                    $email,
                    true,
                    'risky',
                    'catch_all',
                    $checks,
                    'Domain accepts all addresses (catch-all); exact mailbox unconfirmed',
                    $suggestion
                );
            }

            if ($probe['status'] === 'unknown') {
                return $this->result(
                    $email,
                    true,
                    'unknown',
                    'unknown',
                    $checks,
                    $probe['reason'],
                    $suggestion
                );
            }

            return $this->result(
                $email,
                true,
                $isDisposable ? 'risky' : 'valid',
                true,
                $checks,
                $suggestion ? 'Possible typo: did you mean '.$local.'@'.$suggestion.'?' : null,
                $suggestion
            );
        }

        // Valid syntax + MX (without SMTP mailbox probe)
        $status = ($isDisposable || $suggestion) ? 'risky' : 'valid';
        $reason = $suggestion
            ? 'Possible domain typo (did you mean '.$local.'@'.$suggestion.'?)'
            : ($isDisposable ? 'Disposable email domain' : null);

        return $this->result(
            $email,
            true,
            $status,
            $checks['mx'] === true ? 'domain_ok' : 'syntax_only',
            $checks,
            $reason,
            $suggestion
        );
    }

    /**
     * Verify a list of raw email strings (deduplicated).
     *
     * @param  array<int, string>  $emails
     * @return array{
     *   valid_count: int,
     *   invalid_count: int,
     *   risky_count: int,
     *   unknown_count: int,
     *   valid_emails: array<int, string>,
     *   invalid_emails: array<int, string>,
     *   results: array<int, array<string, mixed>>
     * }
     */
    public function verifyMany(array $emails, bool $checkDns = true, bool $checkSmtp = false): array
    {
        $seen = [];
        $validEmails = [];
        $invalidEmails = [];
        $results = [];
        $riskyCount = 0;
        $unknownCount = 0;

        foreach ($emails as $raw) {
            $normalized = strtolower(trim((string) $raw));
            if ($normalized === '' || isset($seen[$normalized])) {
                continue;
            }
            $seen[$normalized] = true;

            $res = $this->verify($normalized, $checkDns, $checkSmtp);
            $results[] = $res;

            if ($res['valid']) {
                $validEmails[] = $res['email'];
                if ($res['status'] === 'risky') {
                    $riskyCount++;
                } elseif ($res['status'] === 'unknown') {
                    $unknownCount++;
                }
            } else {
                $invalidEmails[] = $res['email'];
            }
        }

        return [
            'valid_count' => count($validEmails),
            'invalid_count' => count($invalidEmails),
            'risky_count' => $riskyCount,
            'unknown_count' => $unknownCount,
            'valid_emails' => $validEmails,
            'invalid_emails' => $invalidEmails,
            'results' => $results,
        ];
    }

    /**
     * Parse delimiter-separated recipient strings into unique trimmed tokens.
     *
     * @return array<int, string>
     */
    public static function parseList(string $raw): array
    {
        $parts = preg_split('/[,;\n\r\t]+/', $raw) ?: [];
        $out = [];
        $seen = [];
        foreach ($parts as $part) {
            $item = trim($part);
            if ($item === '') {
                continue;
            }
            $key = strtolower($item);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $item;
        }

        return $out;
    }

    public function hasValidSyntax(string $email): bool
    {
        if ($email === '' || strlen($email) > 254 || ! str_contains($email, '@')) {
            return false;
        }

        [$local, $domain] = explode('@', $email, 2);
        if ($local === '' || strlen($local) > 64 || $domain === '' || ! str_contains($domain, '.')) {
            return false;
        }

        if (str_starts_with($local, '.') || str_ends_with($local, '.') || str_contains($local, '..')) {
            return false;
        }

        $asciiEmail = $local.'@'.$this->toAsciiDomain($domain);

        if (! filter_var($asciiEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        return (new EmailValidator)->isValid($asciiEmail, new RFCValidation);
    }

    public function isDisposableDomain(string $domain): bool
    {
        $domain = strtolower(trim($domain));
        if (in_array($domain, self::DISPOSABLE_DOMAINS, true)) {
            return true;
        }

        foreach (self::DISPOSABLE_DOMAINS as $disposable) {
            if (str_ends_with($domain, '.'.$disposable)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve MX records (RFC 7505 Null-MX aware) with A/AAAA fallback.
     *
     * @return array{has_mx:bool, hosts:array<int, string>, reason:?string}
     */
    public function resolveDomainMx(string $domain): array
    {
        $ascii = $this->toAsciiDomain($domain);
        if (isset($this->dnsCache[$ascii])) {
            return $this->dnsCache[$ascii];
        }

        if ($this->dnsResolver !== null) {
            return $this->dnsCache[$ascii] = ($this->dnsResolver)($ascii);
        }

        $mxRecords = @dns_get_record($ascii, DNS_MX);
        if (is_array($mxRecords) && count($mxRecords) > 0) {
            // RFC 7505 Null MX: single record with empty target or "."
            $hosts = [];
            usort($mxRecords, fn ($a, $b) => ($a['pri'] ?? 0) <=> ($b['pri'] ?? 0));
            foreach ($mxRecords as $rec) {
                $target = trim((string) ($rec['target'] ?? ''), '.');
                if ($target !== '') {
                    $hosts[] = $target;
                }
            }

            if (empty($hosts)) {
                return $this->dnsCache[$ascii] = [
                    'has_mx' => false,
                    'hosts' => [],
                    'reason' => 'Domain publishes Null MX (does not accept email)',
                ];
            }

            return $this->dnsCache[$ascii] = [
                'has_mx' => true,
                'hosts' => $hosts,
                'reason' => null,
            ];
        }

        // RFC 5321 Section 5.1 fallback to A/AAAA when no MX exists
        $aRecords = @dns_get_record($ascii, DNS_A | DNS_AAAA);
        if (is_array($aRecords) && count($aRecords) > 0) {
            return $this->dnsCache[$ascii] = [
                'has_mx' => true,
                'hosts' => [$ascii],
                'reason' => null,
            ];
        }

        return $this->dnsCache[$ascii] = [
            'has_mx' => false,
            'hosts' => [],
            'reason' => 'Domain has no MX or A/AAAA DNS records',
        ];
    }

    /**
     * Probe remote MX server via SMTP RCPT TO without sending mail.
     * Also tests a random nonexistent address on 250 to detect catch-all domains.
     *
     * @return array{status:string, reason:?string}
     */
    protected function probeMailbox(string $mxHost, string $email, string $domain): array
    {
        $fromEmail = $this->resolveVerifyFromEmail();
        $real = $this->runSmtpProbe($mxHost, $email, $fromEmail);

        if ($real['status'] === 'undeliverable') {
            return [
                'status' => 'undeliverable',
                'reason' => 'Mailbox rejected by MX ('.$real['code'].': '.$real['message'].')',
            ];
        }

        if ($real['status'] === 'unknown') {
            return [
                'status' => 'unknown',
                'reason' => $real['message'],
            ];
        }

        // Catch-all check: probe a guaranteed-fake address on the same MX host
        $fakeEmail = 'bes-verify-'.Str::lower(Str::random(14)).'@'.$domain;
        $catchAllProbe = $this->runSmtpProbe($mxHost, $fakeEmail, $fromEmail);
        if ($catchAllProbe['status'] === 'accepted') {
            return [
                'status' => 'catch_all',
                'reason' => 'Catch-all server accepts any address',
            ];
        }

        return ['status' => 'verified', 'reason' => null];
    }

    /**
     * @return array{status:string, code:?int, message:string}
     */
    protected function runSmtpProbe(string $mxHost, string $email, string $fromEmail): array
    {
        if ($this->smtpProber !== null) {
            return ($this->smtpProber)($mxHost, $email, $fromEmail);
        }

        $timeout = max(2, (int) config('email_sender.smtp_verify_timeout', 5));
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            "tcp://{$mxHost}:25",
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT
        );

        if (! $socket) {
            return [
                'status' => 'unknown',
                'code' => null,
                'message' => 'SMTP port 25 unreachable ('.$errstr.')',
            ];
        }

        stream_set_timeout($socket, $timeout);

        try {
            $banner = $this->readSmtpResponse($socket);
            if (! str_starts_with($banner, '220')) {
                return ['status' => 'unknown', 'code' => (int) substr($banner, 0, 3), 'message' => 'Unexpected SMTP banner'];
            }

            $heloDomain = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';
            fwrite($socket, "EHLO {$heloDomain}\r\n");
            $ehlo = $this->readSmtpResponse($socket);
            if (! str_starts_with($ehlo, '250')) {
                fwrite($socket, "HELO {$heloDomain}\r\n");
                $this->readSmtpResponse($socket);
            }

            fwrite($socket, "MAIL FROM:<{$fromEmail}>\r\n");
            $mailFrom = $this->readSmtpResponse($socket);
            if (! str_starts_with($mailFrom, '250')) {
                return ['status' => 'unknown', 'code' => (int) substr($mailFrom, 0, 3), 'message' => trim($mailFrom)];
            }

            fwrite($socket, "RCPT TO:<{$email}>\r\n");
            $rcpt = $this->readSmtpResponse($socket);
            $code = (int) substr($rcpt, 0, 3);

            fwrite($socket, "QUIT\r\n");

            if ($code >= 200 && $code < 300) {
                return ['status' => 'accepted', 'code' => $code, 'message' => trim($rcpt)];
            }

            if (in_array($code, [550, 551, 553, 554], true)) {
                return ['status' => 'undeliverable', 'code' => $code, 'message' => trim($rcpt)];
            }

            return ['status' => 'unknown', 'code' => $code, 'message' => 'Temporary or policy response ('.trim($rcpt).')'];
        } finally {
            @fclose($socket);
        }
    }

    private function readSmtpResponse($socket): string
    {
        $response = '';
        while (! feof($socket)) {
            $line = fgets($socket, 515);
            if ($line === false) {
                break;
            }
            $response .= $line;
            // Multiline SMTP response uses '-' at index 3; final line uses ' '
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }

        return trim($response);
    }

    private function resolveVerifyFromEmail(): string
    {
        $configured = config('email_sender.smtp_verify_from') ?: config('mail.from.address');
        if (is_string($configured) && filter_var($configured, FILTER_VALIDATE_EMAIL)) {
            return $configured;
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'example.com';

        return 'verify@'.($host === 'localhost' ? 'example.com' : $host);
    }

    private function toAsciiDomain(string $domain): string
    {
        if (function_exists('idn_to_ascii')) {
            $ascii = @idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                return strtolower($ascii);
            }
        }

        return strtolower($domain);
    }

    private function result(
        string $email,
        bool $valid,
        string $status,
        bool|string $exists,
        array $checks,
        ?string $reason = null,
        ?string $suggestion = null
    ): array {
        return [
            'email' => $email,
            'valid' => $valid,
            'status' => $status,
            'exists' => $exists,
            'checks' => $checks,
            'reason' => $reason,
            'suggestion' => $suggestion,
        ];
    }
}
