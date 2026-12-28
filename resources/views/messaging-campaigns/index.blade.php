@extends('layouts.app')

@section('title', 'Messaging Campaigns - BulkMailer')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('home') }}">Dashboard</a></li>
    <li class="breadcrumb-item active">Messaging Campaigns</li>
@endsection

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center mb-4" style="gap:12px;">
    <div>
        <h1 style="font-size:20px;font-weight:600;margin:0;letter-spacing:-0.3px;">Messaging Campaigns</h1>
        <p style="font-size:13px;color:#64748b;margin:2px 0 0;">Bulk WhatsApp, Telegram &amp; MAX broadcasts with delivery/read tracking</p>
    </div>
    <div class="d-flex gap-2">
        <a href="{{ route('green-api-instances.index') }}" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-qr-code me-1"></i>Instances
        </a>
        <a href="{{ route('messaging-campaigns.create') }}" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i>New Campaign
        </a>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show py-2 px-3 mb-3"><i class="bi bi-check-circle me-2"></i>{{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
@endif
@if(session('warning'))
    <div class="alert alert-warning alert-dismissible fade show py-2 px-3 mb-3"><i class="bi bi-exclamation-circle me-2"></i>{{ session('warning') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
@endif

<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card"><div class="card-body py-3">
            <div style="font-size:11px;text-transform:uppercase;color:#64748b;font-weight:600;">Campaigns</div>
            <div style="font-size:24px;font-weight:700;">{{ number_format($summary['campaigns']) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card"><div class="card-body py-3">
            <div style="font-size:11px;text-transform:uppercase;color:#64748b;font-weight:600;">Sent</div>
            <div style="font-size:24px;font-weight:700;color:#2563eb;">{{ number_format($summary['sent']) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card"><div class="card-body py-3">
            <div style="font-size:11px;text-transform:uppercase;color:#64748b;font-weight:600;">Delivered</div>
            <div style="font-size:24px;font-weight:700;color:#16a34a;">{{ number_format($summary['delivered']) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card"><div class="card-body py-3">
            <div style="font-size:11px;text-transform:uppercase;color:#64748b;font-weight:600;">Read</div>
            <div style="font-size:24px;font-weight:700;color:#0f172a;">{{ number_format($summary['read']) }}</div>
        </div></div>
    </div>
</div>

<div class="d-flex gap-2 mb-3 flex-wrap">
    <a href="{{ route('messaging-campaigns.index') }}" class="btn btn-sm {{ empty($channel) ? 'btn-primary' : 'btn-outline-primary' }}">All</a>
    @foreach(config('green_api.channels', []) as $key => $label)
        <a href="{{ route('messaging-campaigns.index', ['channel' => $key]) }}" class="btn btn-sm {{ $channel === $key ? 'btn-primary' : 'btn-outline-primary' }}">{{ $label }}</a>
    @endforeach
</div>

<div class="card">
    <div class="card-body p-0">
        @if($campaigns->isEmpty())
            <div class="text-center py-5">
                <i class="bi bi-chat-square-text" style="font-size:34px;color:#94a3b8;"></i>
                <h6 class="mt-3 mb-1 fw-semibold">No messaging campaigns yet</h6>
                <p class="text-muted mb-3" style="font-size:13px;">Send personalized text or media messages across WhatsApp, Telegram, or MAX.</p>
                <a href="{{ route('messaging-campaigns.create') }}" class="btn btn-primary btn-sm">Launch First Campaign</a>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Campaign</th>
                            <th>Channel / Instance</th>
                            <th>Status</th>
                            <th>Progress</th>
                            <th>Delivered / Read</th>
                            <th>Created</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($campaigns as $c)
                            @php
                                $badge = match($c->status) {
                                    'completed' => 'success',
                                    'processing', 'queued' => 'warning',
                                    'scheduled' => 'info',
                                    'failed' => 'danger',
                                    default => 'secondary',
                                };
                            @endphp
                            <tr>
                                <td>
                                    <a href="{{ route('messaging-campaigns.show', $c) }}" class="fw-semibold text-decoration-none" style="color:#0f172a;">{{ $c->name }}</a>
                                    @if($c->media_type)
                                        <span class="badge bg-light text-dark border ms-1"><i class="bi bi-paperclip"></i> {{ $c->media_type }}</span>
                                    @endif
                                    <div class="text-truncate text-muted" style="font-size:12px;max-width:260px;">{{ $c->message_body }}</div>
                                </td>
                                <td>
                                    <span class="badge {{ $c->channel === 'whatsapp' ? 'bg-success' : ($c->channel === 'telegram' ? 'bg-info' : 'bg-dark') }}">{{ $c->channel_label }}</span>
                                    <div style="font-size:11.5px;color:#64748b;">
                                        {{ $c->rotate_instances ? 'Auto-rotate' : ($c->instance?->name ?? 'Default') }}
                                    </div>
                                </td>
                                <td><span class="badge bg-{{ $badge }}">{{ ucfirst($c->status) }}</span></td>
                                <td style="min-width:140px;">
                                    <div class="d-flex justify-content-between" style="font-size:11.5px;">
                                        <span>{{ $c->sent_count }}/{{ $c->total_recipients }}</span>
                                        <span class="text-danger">{{ $c->failed_count > 0 ? $c->failed_count.' failed' : '' }}</span>
                                    </div>
                                    <div class="progress mt-1" style="height:6px;">
                                        <div class="progress-bar bg-dark" style="width:{{ $c->progress_percent }}%;"></div>
                                    </div>
                                </td>
                                <td>
                                    <span class="fw-medium">{{ $c->delivered_count }}</span> <small class="text-muted">({{ $c->delivery_rate }}%)</small>
                                    <span class="text-muted mx-1">&middot;</span>
                                    <span class="fw-medium text-primary">{{ $c->read_count }}</span> <small class="text-muted">read</small>
                                </td>
                                <td><small class="text-muted">{{ $c->created_at->diffForHumans() }}</small></td>
                                <td class="text-end">
                                    <a href="{{ route('messaging-campaigns.show', $c) }}" class="btn btn-sm btn-outline-primary">View</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($campaigns->hasPages())
                <div class="p-3 border-top">{{ $campaigns->links() }}</div>
            @endif
        @endif
    </div>
</div>
@endsection
