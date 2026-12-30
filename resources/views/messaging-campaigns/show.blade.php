@extends('layouts.app')

@section('title', $campaign->name.' - Messaging Campaign')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('home') }}">Dashboard</a></li>
    <li class="breadcrumb-item"><a href="{{ route('messaging-campaigns.index') }}">Messaging Campaigns</a></li>
    <li class="breadcrumb-item active">{{ $campaign->name }}</li>
@endsection

@section('content')
@php
    $badge = match($campaign->status) {
        'completed' => 'success',
        'processing', 'queued' => 'warning',
        'scheduled' => 'info',
        'failed' => 'danger',
        default => 'secondary',
    };
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4" style="gap:12px;">
    <div>
        <div class="d-flex align-items-center gap-2">
            <h1 style="font-size:20px;font-weight:600;margin:0;">{{ $campaign->name }}</h1>
            <span class="badge bg-dark">{{ $campaign->channel_label }}</span>
            <span class="badge bg-{{ $badge }}" id="statusBadge">{{ ucfirst($campaign->status) }}</span>
        </div>
        <p style="font-size:13px;color:#64748b;margin:2px 0 0;">
            Instance: {{ $campaign->rotate_instances ? 'Auto-rotate' : ($campaign->instance?->name ?? 'Default') }}
            @if($campaign->scheduled_at) &middot; Scheduled: {{ $campaign->scheduled_at->format('M d, Y g:i A') }} @endif
        </p>
    </div>
    <div class="d-flex gap-2">
        @if(in_array($campaign->status, ['queued', 'processing', 'scheduled'], true))
            <form action="{{ route('messaging-campaigns.pause', $campaign) }}" method="POST">@csrf
                <button class="btn btn-outline-warning btn-sm"><i class="bi bi-pause-fill me-1"></i>Pause</button>
            </form>
        @elseif($campaign->status === 'paused')
            <form action="{{ route('messaging-campaigns.resume', $campaign) }}" method="POST">@csrf
                <button class="btn btn-primary btn-sm"><i class="bi bi-play-fill me-1"></i>Resume</button>
            </form>
        @endif
        @if($campaign->failed_count > 0)
            <form action="{{ route('messaging-campaigns.retry-failed', $campaign) }}" method="POST">@csrf
                <button class="btn btn-outline-primary btn-sm"><i class="bi bi-arrow-clockwise me-1"></i>Retry Failed ({{ $campaign->failed_count }})</button>
            </form>
        @endif
        <form action="{{ route('messaging-campaigns.destroy', $campaign) }}" method="POST" onsubmit="return confirm('Delete this campaign and its logs?')">
            @csrf @method('DELETE')
            <button class="btn btn-outline-danger btn-sm"><i class="bi bi-trash"></i></button>
        </form>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show py-2 px-3 mb-3"><i class="bi bi-check-circle me-2"></i>{{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
@endif

{{-- Live Delivery Funnel --}}
<div class="row g-3 mb-3">
    <div class="col-6 col-md-2">
        <div class="card"><div class="card-body py-3 text-center">
            <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Total</div>
            <div style="font-size:22px;font-weight:700;" id="cntTotal">{{ $campaign->total_recipients }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-2">
        <div class="card"><div class="card-body py-3 text-center">
            <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Pending</div>
            <div style="font-size:22px;font-weight:700;color:#d97706;" id="cntPending">{{ $campaign->pending_count }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-2">
        <div class="card"><div class="card-body py-3 text-center">
            <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Sent</div>
            <div style="font-size:22px;font-weight:700;color:#2563eb;" id="cntSent">{{ $campaign->sent_count }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-2">
        <div class="card"><div class="card-body py-3 text-center">
            <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Delivered</div>
            <div style="font-size:22px;font-weight:700;color:#16a34a;" id="cntDelivered">{{ $campaign->delivered_count }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-2">
        <div class="card"><div class="card-body py-3 text-center">
            <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Read</div>
            <div style="font-size:22px;font-weight:700;color:#0f172a;" id="cntRead">{{ $campaign->read_count }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-2">
        <div class="card"><div class="card-body py-3 text-center">
            <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Failed</div>
            <div style="font-size:22px;font-weight:700;color:#dc2626;" id="cntFailed">{{ $campaign->failed_count }}</div>
        </div></div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-body py-3">
        <div class="d-flex justify-content-between mb-1" style="font-size:12px;">
            <span class="fw-medium">Overall Progress</span>
            <span id="pctLabel">{{ $campaign->progress_percent }}%</span>
        </div>
        <div class="progress" style="height:8px;">
            <div class="progress-bar bg-dark" id="progressBar" style="width:{{ $campaign->progress_percent }}%;"></div>
        </div>
    </div>
</div>

@if($campaign->message_body || $campaign->media_filename)
    <div class="card mb-3">
        <div class="card-header"><h5 class="card-title">Message Preview</h5></div>
        <div class="card-body" style="white-space:pre-wrap;font-size:13px;">{{ $campaign->message_body }}@if($campaign->media_filename)<div class="mt-2"><span class="badge bg-light text-dark border"><i class="bi bi-paperclip me-1"></i>{{ $campaign->media_filename }} ({{ $campaign->media_type }})</span></div>@endif</div>
    </div>
@endif

<div class="d-flex gap-2 mb-3 flex-wrap">
    @foreach(['' => 'All', 'queued' => 'Queued', 'sent' => 'Sent', 'delivered' => 'Delivered', 'read' => 'Read', 'failed' => 'Failed'] as $k => $lbl)
        <a href="{{ route('messaging-campaigns.show', array_filter(['messaging_campaign' => $campaign, 'status' => $k])) }}"
           class="btn btn-sm {{ ($statusFilter ?? '') === $k ? 'btn-primary' : 'btn-outline-primary' }}">{{ $lbl }}</a>
    @endforeach
</div>

<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Recipient</th>
                        <th>Chat ID</th>
                        <th>Instance</th>
                        <th>Status</th>
                        <th>Message ID</th>
                        <th>Updated</th>
                        <th>Error</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($recipients as $r)
                        @php
                            $rc = match($r->status) {
                                'read' => 'primary',
                                'delivered' => 'success',
                                'sent' => 'info',
                                'failed' => 'danger',
                                'queued', 'pending' => 'warning',
                                default => 'secondary',
                            };
                        @endphp
                        <tr>
                            <td>
                                <div class="fw-medium">{{ $r->recipient_name ?: ($r->phone ?: $r->chat_id) }}</div>
                                <div style="font-size:11.5px;color:#64748b;">{{ $r->phone }}</div>
                            </td>
                            <td><code style="font-size:11.5px;">{{ $r->chat_id }}</code></td>
                            <td><small>{{ $r->instance?->name ?? '—' }}</small></td>
                            <td><span class="badge bg-{{ $rc }}">{{ ucfirst($r->status) }}</span></td>
                            <td><code style="font-size:11px;">{{ $r->provider_message_id ?: '—' }}</code></td>
                            <td><small class="text-muted">{{ ($r->read_at ?? $r->delivered_at ?? $r->sent_at ?? $r->failed_at ?? $r->updated_at)?->diffForHumans() }}</small></td>
                            <td style="max-width:240px;font-size:12px;" class="text-danger">{{ $r->error_message }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center py-4 text-muted">No recipients in this filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($recipients->hasPages())
            <div class="p-3 border-top">{{ $recipients->links() }}</div>
        @endif
    </div>
</div>
@endsection

@if(in_array($campaign->status, ['queued', 'processing'], true))
@push('scripts')
<script>
setInterval(async function () {
    try {
        const res = await fetch(@json(route('messaging-campaigns.live', $campaign)));
        if (!res.ok) return;
        const d = await res.json();
        document.getElementById('cntTotal').textContent = d.total_recipients;
        document.getElementById('cntPending').textContent = d.pending_count;
        document.getElementById('cntSent').textContent = d.sent_count;
        document.getElementById('cntDelivered').textContent = d.delivered_count;
        document.getElementById('cntRead').textContent = d.read_count;
        document.getElementById('cntFailed').textContent = d.failed_count;
        document.getElementById('pctLabel').textContent = d.progress_percent + '%';
        document.getElementById('progressBar').style.width = d.progress_percent + '%';
        document.getElementById('statusBadge').textContent = d.status.charAt(0).toUpperCase() + d.status.slice(1);
    } catch (e) {}
}, 5000);
</script>
@endpush
@endif
