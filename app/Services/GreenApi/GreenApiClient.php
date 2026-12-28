<?php

namespace App\Services\GreenApi;

use App\Models\GreenApiInstance;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GreenApiClient
{
    public function getStateInstance(GreenApiInstance $instance): array
    {
        return $this->get($instance, 'getStateInstance');
    }

    public function getQr(GreenApiInstance $instance): array
    {
        return $this->get($instance, 'qr');
    }

    public function linkWithPhoneNumber(GreenApiInstance $instance, string $phone): array
    {
        $digits = PhoneNormalizer::normalize($phone);
        if ($digits === null) {
            throw new RuntimeException('Invalid phone number for pairing.');
        }

        return $this->post($instance, 'getAuthorizationCode', [
            'phoneNumber' => (int) $digits,
        ]);
    }

    public function logout(GreenApiInstance $instance): array
    {
        return $this->get($instance, 'logout');
    }

    public function reboot(GreenApiInstance $instance): array
    {
        return $this->get($instance, 'reboot');
    }

    public function getSettings(GreenApiInstance $instance): array
    {
        return $this->get($instance, 'getSettings');
    }

    public function setSettings(GreenApiInstance $instance, array $settings): array
    {
        return $this->post($instance, 'setSettings', $settings);
    }

    public function getWaSettings(GreenApiInstance $instance): array
    {
        return $this->get($instance, 'getWaSettings');
    }

    /**
     * Verify whether a phone number is registered on WhatsApp.
     *
     * @return array{existsWhatsapp: bool, phone: string, chatId: ?string}
     */
    public function checkWhatsapp(GreenApiInstance $instance, string $phone): array
    {
        $digits = PhoneNormalizer::normalize($phone);
        if ($digits === null) {
            return [
                'existsWhatsapp' => false,
                'phone' => $phone,
                'chatId' => null,
            ];
        }

        $data = $this->post($instance, 'checkWhatsapp', [
            'phoneNumber' => (int) $digits,
        ]);

        $exists = (bool) ($data['existsWhatsapp'] ?? false);

        return [
            'existsWhatsapp' => $exists,
            'phone' => $digits,
            'chatId' => $exists ? $digits.'@c.us' : null,
        ];
    }

    /**
     * Send a plain text message. Returns payload containing `idMessage`.
     */
    public function sendMessage(
        GreenApiInstance $instance,
        string $chatId,
        string $message,
        ?string $quotedMessageId = null
    ): array {
        $payload = [
            'chatId' => $chatId,
            'message' => $message,
        ];

        if (! empty($quotedMessageId)) {
            $payload['quotedMessageId'] = $quotedMessageId;
        }

        return $this->post($instance, 'sendMessage', $payload);
    }

    /**
     * Send media/document from a publicly accessible URL.
     */
    public function sendFileByUrl(
        GreenApiInstance $instance,
        string $chatId,
        string $urlFile,
        string $fileName,
        ?string $caption = null,
        ?string $quotedMessageId = null
    ): array {
        $payload = [
            'chatId' => $chatId,
            'urlFile' => $urlFile,
            'fileName' => $fileName,
        ];

        if ($caption !== null && $caption !== '') {
            $payload['caption'] = $caption;
        }

        if (! empty($quotedMessageId)) {
            $payload['quotedMessageId'] = $quotedMessageId;
        }

        return $this->post($instance, 'sendFileByUrl', $payload);
    }

    /**
     * Send media/document by uploading a local file to GREEN-API media host.
     */
    public function sendFileByUpload(
        GreenApiInstance $instance,
        string $chatId,
        string $localPath,
        string $fileName,
        ?string $caption = null,
        ?string $quotedMessageId = null
    ): array {
        if (! is_file($localPath) || ! is_readable($localPath)) {
            throw new RuntimeException("Attachment file not found or unreadable: {$localPath}");
        }

        $url = $this->endpointUrl($instance, 'sendFileByUpload', useMediaHost: true);
        $fields = [
            'chatId' => $chatId,
            'fileName' => $fileName,
        ];

        if ($caption !== null && $caption !== '') {
            $fields['caption'] = $caption;
        }

        if (! empty($quotedMessageId)) {
            $fields['quotedMessageId'] = $quotedMessageId;
        }

        $stream = fopen($localPath, 'r');
        try {
            $response = Http::timeout($this->timeout())
                ->attach('file', $stream, $fileName)
                ->post($url, $fields);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $this->unwrap($response, 'sendFileByUpload');
    }

    /**
     * Fetch the next notification in GREEN-API's HTTP polling queue (FIFO).
     * Returns null when the queue is empty.
     */
    public function receiveNotification(GreenApiInstance $instance, int $receiveTimeout = 5): ?array
    {
        $url = $this->endpointUrl($instance, 'receiveNotification');
        $response = Http::timeout(max($this->timeout(), $receiveTimeout + 5))
            ->get($url, ['receiveTimeout' => $receiveTimeout]);

        if (! $response->successful()) {
            throw new RuntimeException($this->formatError($response, 'receiveNotification'));
        }

        $body = trim($response->body());
        if ($body === '' || $body === 'null') {
            return null;
        }

        $data = $response->json();

        return is_array($data) && isset($data['receiptId'], $data['body']) ? $data : null;
    }

    /**
     * Acknowledge and delete a notification receipt after processing.
     */
    public function deleteNotification(GreenApiInstance $instance, int $receiptId): array
    {
        $url = $this->endpointUrl($instance, 'deleteNotification', false, (string) $receiptId);
        $response = Http::timeout($this->timeout())->delete($url);

        return $this->unwrap($response, 'deleteNotification');
    }

    /**
     * Configure webhook endpoint and event flags on the GREEN-API instance.
     */
    public function configureWebhook(GreenApiInstance $instance, string $webhookUrl): array
    {
        return $this->setSettings($instance, [
            'webhookUrl' => $webhookUrl,
            'outgoingWebhook' => 'yes',
            'incomingWebhook' => 'yes',
            'stateWebhook' => 'yes',
            'outgoingMessageWebhook' => 'yes',
            'outgoingAPIMessageWebhook' => 'yes',
        ]);
    }

    private function get(GreenApiInstance $instance, string $method): array
    {
        $response = Http::timeout($this->timeout())
            ->acceptJson()
            ->get($this->endpointUrl($instance, $method));

        return $this->unwrap($response, $method);
    }

    private function post(GreenApiInstance $instance, string $method, array $payload): array
    {
        $response = Http::timeout($this->timeout())
            ->acceptJson()
            ->asJson()
            ->post($this->endpointUrl($instance, $method), $payload);

        return $this->unwrap($response, $method);
    }

    private function endpointUrl(
        GreenApiInstance $instance,
        string $method,
        bool $useMediaHost = false,
        ?string $suffix = null
    ): string {
        $base = $useMediaHost && ! empty($instance->media_url)
            ? rtrim($instance->media_url, '/')
            : rtrim($instance->api_url ?: (string) config('green_api.default_api_url', 'https://api.green-api.com'), '/');

        $url = "{$base}/waInstance{$instance->id_instance}/{$method}/{$instance->api_token_instance}";

        if ($suffix !== null && $suffix !== '') {
            $url .= '/'.ltrim($suffix, '/');
        }

        return $url;
    }

    private function unwrap(Response $response, string $method): array
    {
        if (! $response->successful()) {
            throw new RuntimeException($this->formatError($response, $method));
        }

        $json = $response->json();

        return is_array($json) ? $json : ['raw' => $response->body()];
    }

    private function formatError(Response $response, string $method): string
    {
        $status = $response->status();
        $json = $response->json();
        $detail = '';

        if (is_array($json)) {
            $detail = (string) ($json['message'] ?? $json['error'] ?? '');
        }

        if ($detail === '') {
            $detail = mb_substr(trim($response->body()), 0, 200);
        }

        return "GREEN-API {$method} failed (HTTP {$status})".($detail !== '' ? ": {$detail}" : '');
    }

    private function timeout(): int
    {
        return max(5, (int) config('green_api.timeout', 20));
    }
}
