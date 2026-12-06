<?php

namespace Tests\Unit;

use App\Models\EmailAccount;
use App\Services\CampaignPreflight;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Tests\TestCase;

class CampaignPreflightTest extends TestCase
{
    private function makeAccount(string $encryption, int $port): EmailAccount
    {
        $account = new EmailAccount([
            'name' => 'Test SMTP',
            'email' => 'sender@example.com',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => $port,
            'smtp_username' => 'sender@example.com',
            'smtp_password' => 'secret',
            'smtp_encryption' => $encryption,
            'from_name' => 'Sender',
            'is_active' => true,
        ]);

        return $account;
    }

    public function test_tls_on_port_587_does_not_force_implicit_ssl(): void
    {
        config(['email_sender.mail_timeout' => 42]);

        $transport = CampaignPreflight::buildTransport($this->makeAccount('tls', 587));
        /** @var SocketStream $stream */
        $stream = $transport->getStream();

        $this->assertFalse($stream->isTLS(), 'Port 587 STARTTLS must start plaintext before upgrading via STARTTLS');
        $this->assertSame(587, $stream->getPort());
        $this->assertSame(42.0, $stream->getTimeout());
    }

    public function test_ssl_on_port_465_enables_implicit_tls(): void
    {
        $transport = CampaignPreflight::buildTransport($this->makeAccount('ssl', 465));
        /** @var SocketStream $stream */
        $stream = $transport->getStream();

        $this->assertTrue($stream->isTLS(), 'Port 465 SMTPS must enable implicit TLS');
        $this->assertSame(465, $stream->getPort());
    }

    public function test_none_encryption_disables_implicit_tls(): void
    {
        $transport = CampaignPreflight::buildTransport($this->makeAccount('none', 25));
        /** @var SocketStream $stream */
        $stream = $transport->getStream();

        $this->assertFalse($stream->isTLS());
        $this->assertSame(25, $stream->getPort());
    }

    public function test_check_blocks_missing_account(): void
    {
        $errors = CampaignPreflight::check(null);

        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('No sending account configured', $errors[0]);
    }
}
