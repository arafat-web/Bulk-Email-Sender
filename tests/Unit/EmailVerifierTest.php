<?php

namespace Tests\Unit;

use App\Services\EmailVerifier;
use Tests\TestCase;

class EmailVerifierTest extends TestCase
{
    public function test_rejects_malformed_syntax_and_dot_edge_cases(): void
    {
        $verifier = new EmailVerifier(fn () => ['has_mx' => true, 'hosts' => ['mx.example.org'], 'reason' => null]);

        foreach (['plainaddress', '.dot@example.org', 'a..b@example.org', 'user@nodot', str_repeat('a', 65).'@example.org'] as $bad) {
            $res = $verifier->verify($bad, checkDns: false);
            $this->assertFalse($res['valid'], "Expected invalid for {$bad}");
            $this->assertSame('invalid', $res['status']);
            $this->assertFalse($res['checks']['syntax']);
        }
    }

    public function test_blocks_disposable_domains_including_subdomains(): void
    {
        config(['email_sender.block_disposable_emails' => true]);
        $verifier = new EmailVerifier(fn () => ['has_mx' => true, 'hosts' => ['mx.mailinator.com'], 'reason' => null]);

        $res1 = $verifier->verify('temp@mailinator.com');
        $this->assertFalse($res1['valid']);
        $this->assertTrue($res1['checks']['disposable']);

        $res2 = $verifier->verify('temp@sub.10minutemail.com');
        $this->assertFalse($res2['valid']);
        $this->assertTrue($res2['checks']['disposable']);
    }

    public function test_flags_common_domain_typos_as_risky_with_suggestion(): void
    {
        config(['email_sender.verify_dns_mx' => true]);
        $verifier = new EmailVerifier(fn () => ['has_mx' => true, 'hosts' => ['mx.gmial.com'], 'reason' => null]);

        $res = $verifier->verify('User@gmial.com');
        $this->assertTrue($res['valid']);
        $this->assertSame('risky', $res['status']);
        $this->assertSame('gmail.com', $res['suggestion']);
    }

    public function test_rejects_domain_without_mx_and_caches_dns_lookups(): void
    {
        config(['email_sender.verify_dns_mx' => true]);
        $lookups = 0;

        $verifier = new EmailVerifier(function (string $domain) use (&$lookups) {
            $lookups++;
            if ($domain === 'dead.invalid') {
                return ['has_mx' => false, 'hosts' => [], 'reason' => 'No MX record'];
            }

            return ['has_mx' => true, 'hosts' => ['mx.'.$domain], 'reason' => null];
        });

        $dead = $verifier->verify('nobody@dead.invalid');
        $this->assertFalse($dead['valid']);
        $this->assertFalse($dead['checks']['mx']);

        $ok1 = $verifier->verify('one@acme.org');
        $ok2 = $verifier->verify('two@acme.org');
        $this->assertTrue($ok1['valid']);
        $this->assertTrue($ok2['valid']);
        $this->assertSame(2, $lookups, 'Expected per-domain DNS cache to prevent duplicate lookups for acme.org');
    }

    public function test_smtp_probe_distinguishes_verified_catch_all_undeliverable_and_unknown(): void
    {
        config(['email_sender.verify_dns_mx' => true]);
        $dns = fn (string $domain) => ['has_mx' => true, 'hosts' => ['mx.'.$domain], 'reason' => null];

        // 1. Real accepted, random fake rejected -> verified
        $verified = new EmailVerifier($dns, fn ($host, $email) => str_starts_with($email, 'bes-verify-')
            ? ['status' => 'undeliverable', 'code' => 550, 'message' => '550 5.1.1 User unknown']
            : ['status' => 'accepted', 'code' => 250, 'message' => '250 OK']);
        $r1 = $verified->verify('real@company.com', checkDns: true, checkSmtp: true);
        $this->assertTrue($r1['valid']);
        $this->assertSame('valid', $r1['status']);
        $this->assertTrue($r1['exists']);

        // 2. Both real & fake accepted -> catch-all
        $catchAll = new EmailVerifier($dns, fn () => ['status' => 'accepted', 'code' => 250, 'message' => '250 OK']);
        $r2 = $catchAll->verify('any@catchall.com', checkDns: true, checkSmtp: true);
        $this->assertTrue($r2['valid']);
        $this->assertSame('risky', $r2['status']);
        $this->assertSame('catch_all', $r2['exists']);

        // 3. Real rejected 550 -> invalid / undeliverable
        $bounced = new EmailVerifier($dns, fn () => ['status' => 'undeliverable', 'code' => 550, 'message' => '550 No such user']);
        $r3 = $bounced->verify('missing@company.com', checkDns: true, checkSmtp: true);
        $this->assertFalse($r3['valid']);
        $this->assertSame('invalid', $r3['status']);
        $this->assertFalse($r3['exists']);

        // 4. Port 25 blocked / timeout -> unknown (never falsely marked invalid)
        $blocked = new EmailVerifier($dns, fn () => ['status' => 'unknown', 'code' => null, 'message' => 'SMTP port 25 unreachable']);
        $r4 = $blocked->verify('someone@company.com', checkDns: true, checkSmtp: true);
        $this->assertTrue($r4['valid']);
        $this->assertSame('unknown', $r4['status']);
        $this->assertSame('unknown', $r4['exists']);
    }
}
