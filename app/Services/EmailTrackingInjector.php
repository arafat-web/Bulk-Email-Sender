<?php

namespace App\Services;

use App\Models\CampaignLink;
use App\Models\CampaignRecipient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Injects per-recipient open tracking pixel URLs and wraps outbound
 * HTTP/HTTPS links for click tracking without breaking email delivery.
 */
class EmailTrackingInjector
{
    /**
     * Prepare tracked body HTML and tracking pixel URL for a single recipient.
     *
     * @return array{body:string, pixel_url:?string, token:?string}
     */
    public function prepare(string $body, ?int $campaignId, string $recipientEmail): array
    {
        if (! $campaignId || ! filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            return ['body' => $body, 'pixel_url' => null, 'token' => null];
        }

        $trackOpens = (bool) config('email_sender.track_opens', true);
        $trackClicks = (bool) config('email_sender.track_clicks', true);

        if (! $trackOpens && ! $trackClicks) {
            return ['body' => $body, 'pixel_url' => null, 'token' => null];
        }

        try {
            $email = strtolower(trim($recipientEmail));
            $recipient = CampaignRecipient::firstOrCreate(
                ['campaign_id' => $campaignId, 'email' => $email],
                ['status' => CampaignRecipient::STATUS_QUEUED, 'tracking_token' => Str::random(32)]
            );
            $token = $recipient->ensureTrackingToken();

            $wrappedBody = $trackClicks
                ? $this->wrapLinks($body, $campaignId, $token)
                : $body;

            $pixelUrl = $trackOpens
                ? route('track.open', ['token' => $token])
                : null;

            return [
                'body' => $wrappedBody,
                'pixel_url' => $pixelUrl,
                'token' => $token,
            ];
        } catch (\Throwable $t) {
            Log::warning('Email tracking injection skipped: '.$t->getMessage(), [
                'campaign_id' => $campaignId,
                'email' => $recipientEmail,
            ]);

            return ['body' => $body, 'pixel_url' => null, 'token' => null];
        }
    }

    /**
     * Rewrite http/https anchor hrefs to tracked redirect URLs.
     */
    public function wrapLinks(string $html, int $campaignId, string $token): string
    {
        return preg_replace_callback(
            '/(<a\b[^>]*?\bhref\s*=\s*)(["\'])([^"\']+)\2/i',
            function (array $matches) use ($campaignId, $token) {
                $prefix = $matches[1];
                $quote = $matches[2];
                $rawHref = trim($matches[3]);

                $decodedUrl = html_entity_decode($rawHref, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (! $this->shouldTrackUrl($decodedUrl)) {
                    return $matches[0];
                }

                $link = CampaignLink::firstOrCreate(
                    ['campaign_id' => $campaignId, 'url_hash' => hash('sha256', $decodedUrl)],
                    ['url' => $decodedUrl]
                );

                $trackedUrl = route('track.click', ['token' => $token, 'link' => $link->id]);

                return $prefix.$quote.e($trackedUrl).$quote;
            },
            $html
        ) ?? $html;
    }

    private function shouldTrackUrl(string $url): bool
    {
        if (! preg_match('#^https?://#i', $url)) {
            return false;
        }

        $lower = strtolower($url);
        if (str_contains($lower, '/unsubscribe') || str_contains($lower, '/t/c/') || str_contains($lower, '/t/o/')) {
            return false;
        }

        return (bool) filter_var($url, FILTER_VALIDATE_URL);
    }
}
