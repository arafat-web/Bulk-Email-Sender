<?php

namespace App\Http\Controllers;

use App\Models\CampaignLink;
use App\Models\CampaignLinkClick;
use App\Models\CampaignRecipient;
use App\Models\OneTimeSender;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class EmailTrackingController extends Controller
{
    // 1x1 transparent PNG (68 bytes)
    private const PIXEL_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    /**
     * Record an email open and serve a 1x1 transparent PNG.
     * GET /t/o/{token}.png
     */
    public function open(string $token): Response
    {
        try {
            $recipient = CampaignRecipient::where('tracking_token', $token)->first();
            if ($recipient) {
                $this->recordOpen($recipient);
            }
        } catch (\Throwable $t) {
            // Never return an error image to the recipient's inbox.
        }

        return response(base64_decode(self::PIXEL_PNG_BASE64), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => 'Sat, 01 Jan 2000 00:00:00 GMT',
        ]);
    }

    /**
     * Record a link click (and implicit open if blocked) then 302 redirect.
     * GET /t/c/{token}/{link}
     */
    public function click(Request $request, string $token, int $link)
    {
        $recipient = CampaignRecipient::where('tracking_token', $token)->first();
        $campaignLink = CampaignLink::find($link);

        if (! $campaignLink || ! preg_match('#^https?://#i', (string) $campaignLink->url)) {
            abort(404);
        }

        // Prevent cross-campaign token/link tampering
        if ($recipient && (int) $recipient->campaign_id !== (int) $campaignLink->campaign_id) {
            abort(404);
        }

        try {
            if ($recipient) {
                $this->recordClick($recipient, $campaignLink, $request);
            }
        } catch (\Throwable $t) {
            // Redirect user cleanly even if analytics write fails.
        }

        return redirect()->away($campaignLink->url, 302);
    }

    private function recordOpen(CampaignRecipient $recipient): void
    {
        $isFirstOpen = $recipient->opened_at === null;
        $now = now();

        $recipient->increment('open_count');
        $recipient->forceFill([
            'opened_at' => $recipient->opened_at ?? $now,
            'last_opened_at' => $now,
        ])->saveQuietly();

        $campaign = OneTimeSender::find($recipient->campaign_id);
        if ($campaign) {
            $campaign->increment('total_opens_count');
            if ($isFirstOpen) {
                $campaign->increment('unique_opens_count');
            }
        }
    }

    private function recordClick(CampaignRecipient $recipient, CampaignLink $campaignLink, Request $request): void
    {
        // Clicking proves the email was opened even if images were blocked
        if ($recipient->opened_at === null) {
            $this->recordOpen($recipient);
        }

        $isFirstCampaignClick = $recipient->first_clicked_at === null;
        $hasClickedThisLink = CampaignLinkClick::where('campaign_link_id', $campaignLink->id)
            ->where('recipient_id', $recipient->id)
            ->exists();

        CampaignLinkClick::create([
            'campaign_id' => $recipient->campaign_id,
            'campaign_link_id' => $campaignLink->id,
            'recipient_id' => $recipient->id,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent() ? mb_substr((string) $request->userAgent(), 0, 500) : null,
            'clicked_at' => now(),
        ]);

        $recipient->increment('click_count');
        if ($isFirstCampaignClick) {
            $recipient->forceFill(['first_clicked_at' => now()])->saveQuietly();
        }

        $campaignLink->increment('clicks_count');
        if (! $hasClickedThisLink) {
            $campaignLink->increment('unique_clicks_count');
        }

        $campaign = OneTimeSender::find($recipient->campaign_id);
        if ($campaign) {
            $campaign->increment('total_clicks_count');
            if ($isFirstCampaignClick) {
                $campaign->increment('unique_clicks_count');
            }
        }
    }
}
