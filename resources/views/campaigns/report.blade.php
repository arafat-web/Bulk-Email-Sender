<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Campaign #{{ $campaign->id }} Report</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f8fafc; color: #0f172a; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; }
        .report-wrap { max-width: 960px; margin: 24px auto; background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 28px; }
        .kpi-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin: 20px 0; }
        .kpi { border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px 14px; background: #f8fafc; }
        .kpi .val { font-size: 22px; font-weight: 700; }
        .kpi .lbl { font-size: 11px; text-transform: uppercase; color: #64748b; letter-spacing: .04em; }
        @media print {
            body { background: #fff; }
            .report-wrap { border: 0; margin: 0; padding: 0; max-width: 100%; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>
<div class="report-wrap">
    <div class="d-flex justify-content-between align-items-start mb-3">
        <div>
            <h3 class="mb-1">{{ $campaign->subject ?: '(no subject)' }}</h3>
            <div class="text-muted" style="font-size:13px;">
                Campaign #{{ $campaign->id }} &middot; {{ $campaign->file_name }} &middot;
                Status: <strong>{{ ucfirst($campaign->status) }}</strong> &middot;
                Generated {{ now()->format('Y-m-d H:i') }}
            </div>
        </div>
        <div class="d-flex gap-2 no-print">
            <a href="{{ route('campaigns.export', $campaign) }}" class="btn btn-outline-secondary btn-sm">Export CSV</a>
            <button type="button" onclick="window.print()" class="btn btn-primary btn-sm">Print / Save PDF</button>
            <a href="{{ route('campaigns.show', $campaign) }}" class="btn btn-outline-dark btn-sm">Back</a>
        </div>
    </div>

    <div class="kpi-grid">
        <div class="kpi"><div class="val">{{ number_format($campaign->total_email_address) }}</div><div class="lbl">Total Recipients</div></div>
        <div class="kpi"><div class="val text-success">{{ number_format($campaign->sent_count) }}</div><div class="lbl">Sent</div></div>
        <div class="kpi"><div class="val text-primary">{{ $campaign->open_rate }}%</div><div class="lbl">Open Rate ({{ number_format($campaign->unique_opens_count ?? 0) }})</div></div>
        <div class="kpi"><div class="val" style="color:#7c3aed;">{{ $campaign->click_rate }}%</div><div class="lbl">Click Rate ({{ number_format($campaign->unique_clicks_count ?? 0) }})</div></div>
        <div class="kpi"><div class="val text-danger">{{ number_format($campaign->failed_count) }}</div><div class="lbl">Failed</div></div>
        <div class="kpi"><div class="val text-warning">{{ number_format($campaign->bounced_count ?? 0) }}</div><div class="lbl">Bounced</div></div>
        <div class="kpi"><div class="val text-secondary">{{ number_format($campaign->skipped_count ?? 0) }}</div><div class="lbl">Skipped</div></div>
        <div class="kpi"><div class="val">{{ number_format($campaign->total_clicks_count ?? 0) }}</div><div class="lbl">Total Link Clicks</div></div>
    </div>

    @if($links->count() > 0)
    <h6 class="mt-4 mb-2">Top Clicked Links</h6>
    <table class="table table-sm table-bordered mb-4" style="font-size:13px;">
        <thead class="table-light">
            <tr><th>URL</th><th class="text-end" style="width:120px;">Unique Clicks</th><th class="text-end" style="width:120px;">Total Clicks</th></tr>
        </thead>
        <tbody>
            @foreach($links as $link)
            <tr>
                <td style="word-break:break-all;">{{ $link->url }}</td>
                <td class="text-end">{{ number_format($link->unique_clicks_count) }}</td>
                <td class="text-end">{{ number_format($link->clicks_count) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    <h6 class="mt-4 mb-2">Recipient Activity (Top {{ number_format($recipients->count()) }})</h6>
    <table class="table table-sm table-striped" style="font-size:12px;">
        <thead>
            <tr>
                <th>Email</th>
                <th>Status</th>
                <th class="text-end">Opens</th>
                <th class="text-end">Clicks</th>
                <th>First Opened</th>
                <th>First Clicked</th>
                <th>SMTP / Error Info</th>
            </tr>
        </thead>
        <tbody>
            @foreach($recipients as $r)
            <tr>
                <td>{{ $r->email }}</td>
                <td>{{ $r->status }}</td>
                <td class="text-end">{{ $r->open_count ?? 0 }}</td>
                <td class="text-end">{{ $r->click_count ?? 0 }}</td>
                <td>{{ $r->opened_at?->format('Y-m-d H:i') ?? '—' }}</td>
                <td>{{ $r->first_clicked_at?->format('Y-m-d H:i') ?? '—' }}</td>
                <td>{{ $r->error ?: ($r->smtp_response ?: '—') }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
</div>
</body>
</html>
