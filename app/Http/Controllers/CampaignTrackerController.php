<?php

namespace App\Http\Controllers;

use App\Models\CampaignLink;
use App\Models\CampaignLinkClick;
use App\Models\CampaignRecipient;
use App\Models\OneTimeSender;
use Illuminate\Http\Request;

class CampaignTrackerController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Tracker index — list of campaigns with live counters.
     * Also surfaces queue-level failures (failed_jobs / pending jobs)
     * so pre-tracker failures orphaned in the queue are visible.
     */
    public function index(Request $request)
    {
        $query = OneTimeSender::query()->latest();

        if ($request->filled('status') && in_array($request->status, ['processing', 'queued', 'completed', 'failed'], true)) {
            $query->where('status', $request->status);
        }

        if ($request->filled('q')) {
            $q = trim($request->q);
            $query->where(function ($w) use ($q) {
                $w->where('subject', 'like', "%{$q}%")
                    ->orWhere('file_name', 'like', "%{$q}%");
            });
        }

        $campaigns = $query->paginate(15);
        $campaigns->withQueryString();

        // Prime derived attributes for the view.
        foreach ($campaigns as $campaign) {
            $campaign->refreshStatusFromCounters();
        }

        $queueHealth = $this->queueHealth();

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'campaigns' => $campaigns->map(fn ($c) => $this->serialize($c))->values(),
                'pagination' => [
                    'current_page' => $campaigns->currentPage(),
                    'last_page' => $campaigns->lastPage(),
                    'total' => $campaigns->total(),
                ],
                'queue' => $queueHealth,
            ]);
        }

        return view('campaigns.index', compact('campaigns') + ['queueHealth' => $queueHealth]);
    }

    /**
     * Live detail page for one campaign.
     */
    public function show(OneTimeSender $campaign, Request $request)
    {
        $campaign->refreshStatusFromCounters();

        $status = $request->get('status');
        $search = trim((string) $request->get('q', ''));

        $recipients = CampaignRecipient::forCampaign($campaign->id)
            ->when($status === 'opened', fn ($q) => $q->whereNotNull('opened_at'))
            ->when($status === 'clicked', fn ($q) => $q->where('click_count', '>', 0))
            ->when($status && in_array($status, ['queued', 'sent', 'failed', 'bounced', 'skipped'], true), fn ($q) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where('email', 'like', "%{$search}%"))
            ->latest()
            ->paginate(50);
        $recipients->withQueryString();

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json($this->payload($campaign, $request));
        }

        return view('campaigns.show', compact('campaign', 'recipients', 'status', 'search'));
    }

    /**
     * Lightweight polling endpoint: counters + queue depth.
     * GET /campaigns/{campaign}/live
     */
    public function live(OneTimeSender $campaign)
    {
        $campaign->refresh();
        $campaign->refreshStatusFromCounters();

        $queuedJobs = $this->pendingJobsCount();

        return response()->json([
            'campaign' => $this->serialize($campaign),
            'queue' => [
                'pending_jobs' => $queuedJobs,
            ],
        ]);
    }

    /**
     * JSON for the detail-page poller (counters + recent failures).
     * GET /campaigns/{campaign}/feed?status=&q=&page=
     */
    public function feed(OneTimeSender $campaign, Request $request)
    {
        return response()->json($this->payload($campaign, $request));
    }

    /**
     * Retry all failed recipients of a campaign.
     * POST /campaigns/{campaign}/retry-failed
     */
    public function retryFailed(OneTimeSender $campaign)
    {
        $failed = CampaignRecipient::forCampaign($campaign->id)
            ->withStatus(CampaignRecipient::STATUS_FAILED)
            ->get();

        if ($failed->isEmpty()) {
            return back()->with('error', 'No failed recipients to retry.');
        }

        $mailData = [
            'subject' => $campaign->subject,
            'body' => $this->resolveCampaignBody($campaign),
            'email_account_id' => $this->resolveCampaignAccountId($campaign),
            'campaign_id' => $campaign->id,
        ];

        $useDelay = config('queue.default') !== 'sync';
        $count = 0;

        foreach ($failed as $recipient) {
            $recipient->update(['status' => CampaignRecipient::STATUS_QUEUED, 'error' => null]);
            $job = \App\Jobs\SendEmailJob::dispatch($recipient->email, $mailData);
            if ($useDelay) {
                $job->onQueue('emails')->delay(rand(1, 5));
            }
            $count++;
        }

        // Re-open the campaign so the tracker shows it as active again.
        $campaign->update([
            'status' => 'queued',
            'completed_at' => null,
            'failed_count' => max(0, (int) $campaign->failed_count - $count),
        ]);

        return back()->with('message', "Re-queued {$count} failed recipient(s) for delivery.");
    }

    /**
     * Queue-failures view: reads failed_jobs directly so orphaned failures
     * (sent before the tracker existed) are visible + retryable.
     * GET /campaigns/failures
     */
    public function failures(Request $request)
    {
        $search = trim((string) $request->get('q', ''));
        $perPage = 50;

        $query = \Illuminate\Support\Facades\DB::table('failed_jobs')->orderByDesc('id');
        if ($search !== '') {
            $query->where('payload', 'like', "%{$search}%");
        }
        $total = (clone $query)->count();
        $rows = $query->paginate($perPage);
        $rows->withQueryString();

        // Parse rows for display (email, campaign, error).
        $parser = new \App\Console\Commands\SyncTrackerFromFailedJobs;
        $items = [];
        foreach ($rows as $row) {
            $parsed = $parser->parseRow($row);
            $items[] = [
                'id' => $row->id,
                'uuid' => $row->uuid,
                'email' => $parsed['email'] ?? '(unknown)',
                'campaign_id' => $parsed['campaign_id'],
                'subject' => $parsed['subject'],
                'error' => $parsed['error'],
                'failed_at' => $row->failed_at,
                'campaign_url' => $parsed['campaign_id'] ? route('campaigns.show', $parsed['campaign_id']) : null,
            ];
        }

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'items' => $items,
                'pagination' => [
                    'current_page' => $rows->currentPage(),
                    'last_page' => $rows->lastPage(),
                    'total' => $rows->total(),
                ],
                'queue' => $this->queueHealth(),
            ]);
        }

        $queueHealth = $this->queueHealth();

        return view('campaigns.failures', [
            'items' => $items,
            'rows' => $rows,
            'search' => $search,
            'total' => $total,
            'queueHealth' => $queueHealth,
        ]);
    }

    /**
     * Retry ALL failed_jobs (re-dispatch original job payloads).
     * POST /campaigns/failures/retry-all
     */
    public function retryAllFailures()
    {
        $count = \Illuminate\Support\Facades\DB::table('failed_jobs')->count();
        if ($count === 0) {
            return back()->with('error', 'No failed jobs to retry.');
        }

        \Illuminate\Support\Facades\Artisan::call('queue:retry', ['id' => 'all']);

        return back()->with('message', "Re-queued {$count} failed job(s). Watch them in Live Tracker.");
    }

    /**
     * Forget (delete) ALL failed_jobs.
     * POST /campaigns/failures/forget-all
     */
    public function forgetAllFailures()
    {
        $count = \Illuminate\Support\Facades\DB::table('failed_jobs')->count();
        \Illuminate\Support\Facades\Artisan::call('queue:flush');

        return back()->with('message', "Cleared {$count} failed job(s) from the queue.");
    }

    /**
     * Import orphaned failed_jobs into tracker campaigns.
     * POST /campaigns/failures/sync
     */
    public function syncFailures()
    {
        \Illuminate\Support\Facades\Artisan::call('tracker:sync-failed');

        return back()->with('message', trim(\Illuminate\Support\Facades\Artisan::output()) ?: 'Failed jobs synced into tracker.');
    }

    // ── helpers ──────────────────────────────────────────────

    private function payload(OneTimeSender $campaign, Request $request): array
    {
        $campaign->refresh();
        $campaign->refreshStatusFromCounters();

        $status = $request->get('status');
        $search = trim((string) $request->get('q', ''));

        $base = CampaignRecipient::forCampaign($campaign->id);
        $statusCounts = (clone $base)
            ->selectRaw('status, COUNT(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status')
            ->toArray();

        $recipients = (clone $base)
            ->when($status === 'opened', fn ($q) => $q->whereNotNull('opened_at'))
            ->when($status === 'clicked', fn ($q) => $q->where('click_count', '>', 0))
            ->when($status && in_array($status, ['queued', 'sent', 'failed', 'bounced', 'skipped'], true), fn ($q) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where('email', 'like', "%{$search}%"))
            ->latest()
            ->paginate(50);

        $recentFailures = CampaignRecipient::forCampaign($campaign->id)
            ->whereIn('status', [CampaignRecipient::STATUS_FAILED, CampaignRecipient::STATUS_BOUNCED])
            ->latest()
            ->take(10)
            ->get(['email', 'error', 'attempts', 'updated_at']);

        $links = CampaignLink::where('campaign_id', $campaign->id)
            ->orderByDesc('clicks_count')
            ->take(20)
            ->get(['id', 'url', 'clicks_count', 'unique_clicks_count']);

        $recentClicks = CampaignLinkClick::with(['recipient:id,email', 'link:id,url'])
            ->where('campaign_id', $campaign->id)
            ->latest('clicked_at')
            ->take(15)
            ->get()
            ->map(fn ($c) => [
                'email' => $c->recipient?->email,
                'url' => $c->link?->url,
                'clicked_at' => $c->clicked_at?->toDateTimeString(),
            ]);

        return [
            'campaign' => $this->serialize($campaign, $statusCounts),
            'recipients' => $recipients->getCollection()->map(fn ($r) => [
                'id' => $r->id,
                'email' => $r->email,
                'status' => $r->status,
                'attempts' => $r->attempts,
                'error' => $r->error,
                'message_id' => $r->message_id,
                'smtp_response' => $r->smtp_response,
                'bounced_at' => $r->bounced_at?->toDateTimeString(),
                'sent_at' => $r->sent_at?->toDateTimeString(),
                'opened_at' => $r->opened_at?->toDateTimeString(),
                'last_opened_at' => $r->last_opened_at?->toDateTimeString(),
                'open_count' => (int) ($r->open_count ?? 0),
                'click_count' => (int) ($r->click_count ?? 0),
                'first_clicked_at' => $r->first_clicked_at?->toDateTimeString(),
                'updated_at' => $r->updated_at?->toDateTimeString(),
            ])->values(),
            'links' => $links,
            'recent_clicks' => $recentClicks,
            'timeline' => $this->engagementTimeline($campaign),
            'pagination' => [
                'current_page' => $recipients->currentPage(),
                'last_page' => $recipients->lastPage(),
                'total' => $recipients->total(),
            ],
            'recent_failures' => $recentFailures,
            'queue' => ['pending_jobs' => $this->pendingJobsCount()],
        ];
    }

    /**
     * Stream full campaign analytics & recipient list as CSV.
     * GET /campaigns/{campaign}/export
     */
    public function export(OneTimeSender $campaign)
    {
        $campaign->refreshStatusFromCounters();
        $filename = 'campaign-'.$campaign->id.'-report-'.now()->format('Y-m-d-His').'.csv';

        return response()->streamDownload(function () use ($campaign) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, ['Campaign Report', $campaign->subject ?: '(no subject)']);
            fputcsv($handle, ['Total', $campaign->total_email_address, 'Sent', $campaign->sent_count, 'Failed', $campaign->failed_count, 'Bounced', $campaign->bounced_count ?? 0, 'Skipped', $campaign->skipped_count ?? 0]);
            fputcsv($handle, ['Unique Opens', $campaign->unique_opens_count ?? 0, 'Open Rate %', $campaign->open_rate, 'Unique Clicks', $campaign->unique_clicks_count ?? 0, 'Click Rate %', $campaign->click_rate]);
            fputcsv($handle, []);
            fputcsv($handle, ['email', 'status', 'attempts', 'opened', 'open_count', 'opened_at', 'clicked', 'click_count', 'first_clicked_at', 'message_id', 'smtp_response', 'error', 'sent_at', 'bounced_at']);

            CampaignRecipient::forCampaign($campaign->id)
                ->orderBy('id')
                ->chunkById(500, function ($rows) use ($handle) {
                    foreach ($rows as $r) {
                        fputcsv($handle, [
                            $r->email,
                            $r->status,
                            $r->attempts,
                            $r->opened_at ? 'yes' : 'no',
                            (int) ($r->open_count ?? 0),
                            $r->opened_at?->format('Y-m-d H:i:s') ?? '',
                            ((int) ($r->click_count ?? 0) > 0) ? 'yes' : 'no',
                            (int) ($r->click_count ?? 0),
                            $r->first_clicked_at?->format('Y-m-d H:i:s') ?? '',
                            $r->message_id ?? '',
                            $r->smtp_response ?? '',
                            $r->error ?? '',
                            $r->sent_at?->format('Y-m-d H:i:s') ?? '',
                            $r->bounced_at?->format('Y-m-d H:i:s') ?? '',
                        ]);
                    }
                });

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Render printable / Save-as-PDF campaign report.
     * GET /campaigns/{campaign}/report
     */
    public function report(OneTimeSender $campaign)
    {
        $campaign->refreshStatusFromCounters();
        $links = CampaignLink::where('campaign_id', $campaign->id)
            ->orderByDesc('clicks_count')
            ->get();
        $recipients = CampaignRecipient::forCampaign($campaign->id)
            ->orderByDesc('click_count')
            ->orderByDesc('open_count')
            ->limit(500)
            ->get();

        return view('campaigns.report', compact('campaign', 'links', 'recipients'));
    }

    private function serialize(OneTimeSender $campaign, ?array $statusCounts = null): array
    {
        $total = (int) $campaign->total_email_address;
        $sent = (int) $campaign->sent_count;
        $failed = (int) $campaign->failed_count;
        $bounced = (int) ($campaign->bounced_count ?? 0);
        $skipped = (int) ($campaign->skipped_count ?? 0);
        $processed = $sent + $failed + $bounced + $skipped;
        $pending = max(0, $total - $processed);
        $progress = $total > 0 ? round(($processed / $total) * 100, 1) : 0;

        // Throughput (sends/hour over the trailing hour) + ETA from recipient
        // sent_at timestamps. Null-safe: shows null when nothing sent yet.
        $throughput = $this->throughput($campaign);
        $eta = $throughput['per_hour'] > 0 && $pending > 0
            ? now()->addMinutes(round($pending / $throughput['per_hour'] * 60))->toDateTimeString()
            : null;

        return [
            'id' => $campaign->id,
            'subject' => $campaign->subject,
            'file_name' => $campaign->file_name,
            'type' => $campaign->type ?? 'instant',
            'status' => $campaign->status,
            'total' => $total,
            'sent' => $sent,
            'failed' => $failed,
            'bounced' => $bounced,
            'skipped' => $skipped,
            'unique_opens' => (int) ($campaign->unique_opens_count ?? 0),
            'total_opens' => (int) ($campaign->total_opens_count ?? 0),
            'unique_clicks' => (int) ($campaign->unique_clicks_count ?? 0),
            'total_clicks' => (int) ($campaign->total_clicks_count ?? 0),
            'open_rate' => $campaign->open_rate,
            'click_rate' => $campaign->click_rate,
            'pending' => $pending,
            'processed' => $processed,
            'progress' => $progress,
            'sends_per_hour' => $throughput['per_hour'],
            'sends_last_hour' => $throughput['last_hour'],
            'eta_at' => $eta,
            'last_error' => $campaign->last_error,
            'is_finished' => (bool) $campaign->is_finished,
            'status_counts' => $statusCounts,
            'created_at' => $campaign->created_at?->toDateTimeString(),
            'updated_at' => $campaign->updated_at?->toDateTimeString(),
            'completed_at' => $campaign->completed_at?->toDateTimeString(),
            'show_url' => route('campaigns.show', $campaign),
            'live_url' => route('campaigns.live', $campaign),
            'feed_url' => route('campaigns.feed', $campaign),
        ];
    }

    /**
     * Hourly timeline of opens and clicks for the live Chart.js graph.
     *
     * @return array{labels:array<int, string>, opens:array<int, int>, clicks:array<int, int>}
     */
    private function engagementTimeline(OneTimeSender $campaign): array
    {
        try {
            $opensByHour = [];
            CampaignRecipient::forCampaign($campaign->id)
                ->whereNotNull('opened_at')
                ->get(['opened_at'])
                ->each(function ($row) use (&$opensByHour) {
                    $bucket = $row->opened_at->format('M d H:00');
                    $opensByHour[$bucket] = ($opensByHour[$bucket] ?? 0) + 1;
                });

            $clicksByHour = [];
            CampaignLinkClick::where('campaign_id', $campaign->id)
                ->get(['clicked_at'])
                ->each(function ($row) use (&$clicksByHour) {
                    if ($row->clicked_at) {
                        $bucket = $row->clicked_at->format('M d H:00');
                        $clicksByHour[$bucket] = ($clicksByHour[$bucket] ?? 0) + 1;
                    }
                });

            $labels = array_values(array_unique(array_merge(array_keys($opensByHour), array_keys($clicksByHour))));
            sort($labels);
            $labels = array_slice($labels, -24);

            return [
                'labels' => $labels,
                'opens' => array_map(fn ($l) => $opensByHour[$l] ?? 0, $labels),
                'clicks' => array_map(fn ($l) => $clicksByHour[$l] ?? 0, $labels),
            ];
        } catch (\Throwable $t) {
            return ['labels' => [], 'opens' => [], 'clicks' => []];
        }
    }

    /**
     * Sends/hour over the trailing 60 min, from recipient sent_at stamps.
     * Zero-query fallback when the column/table is unavailable.
     */
    private function throughput(OneTimeSender $campaign): array
    {
        try {
            $lastHour = CampaignRecipient::forCampaign($campaign->id)
                ->where('status', CampaignRecipient::STATUS_SENT)
                ->where('sent_at', '>=', now()->subHour())
                ->count();

            return ['last_hour' => (int) $lastHour, 'per_hour' => (int) $lastHour];
        } catch (\Throwable $e) {
            return ['last_hour' => 0, 'per_hour' => 0];
        }
    }

    private function pendingJobsCount(): int
    {
        return $this->queueHealth()['pending_jobs'] ?? 0;
    }

    /**
     * Queue-level health: pending jobs, failed jobs, recent failure sample.
     * This is what makes pre-tracker failures visible in the UI.
     */
    private function queueHealth(): array
    {
        try {
            if (config('queue.default') !== 'database') {
                return ['pending_jobs' => 0, 'failed_jobs' => 0, 'recent_errors' => []];
            }

            $db = \Illuminate\Support\Facades\DB::class;
            $pending = $db::table('jobs')->count();
            $failed = $db::table('failed_jobs')->count();

            $recent = $db::table('failed_jobs')->orderByDesc('id')->limit(5)->get(['id', 'exception', 'failed_at'])
                ->map(function ($row) {
                    $firstLine = trim(strtok($row->exception ?? '', "\n"));
                    $firstLine = preg_replace('/^[A-Za-z0-9_\\\\]+(Exception|Error):\s*/', '', $firstLine);

                    return [
                        'id' => $row->id,
                        'error' => mb_substr($firstLine, 0, 160),
                        'failed_at' => $row->failed_at,
                    ];
                })->toArray();

            return ['pending_jobs' => $pending, 'failed_jobs' => $failed, 'recent_errors' => $recent];
        } catch (\Throwable $e) {
            return ['pending_jobs' => 0, 'failed_jobs' => 0, 'recent_errors' => []];
        }
    }

    private function resolveCampaignBody(OneTimeSender $campaign): string
    {
        // Body is stored on the campaign at creation so failed recipients
        // can be retried with identical content.
        return (string) ($campaign->body ?? '');
    }

    private function resolveCampaignAccountId(OneTimeSender $campaign): ?int
    {
        try {
            return \App\Models\EmailAccount::getDefault()?->id;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
