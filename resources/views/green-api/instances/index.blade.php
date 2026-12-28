@extends('layouts.app')

@section('title', 'Channel Instances - BulkMailer')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('home') }}">Dashboard</a></li>
    <li class="breadcrumb-item active">Channel Instances</li>
@endsection

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center mb-4" style="gap:12px;">
    <div>
        <h1 style="font-size:20px;font-weight:600;margin:0;letter-spacing:-0.3px;">GREEN-API Channel Instances</h1>
        <p style="font-size:13px;color:#64748b;margin:2px 0 0;">Manage WhatsApp, Telegram &amp; MAX messenger accounts with anti-ban throttling</p>
    </div>
    <div class="d-flex gap-2">
        <a href="{{ route('messaging-campaigns.create') }}" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-send me-1"></i>New Campaign
        </a>
        <a href="{{ route('green-api-instances.create') }}" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i>Add Instance
        </a>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show py-2 px-3 mb-3"><i class="bi bi-check-circle me-2"></i>{{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
@endif
@if(session('warning'))
    <div class="alert alert-warning alert-dismissible fade show py-2 px-3 mb-3"><i class="bi bi-exclamation-circle me-2"></i>{{ session('warning') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
@endif
@if(session('error'))
    <div class="alert alert-danger alert-dismissible fade show py-2 px-3 mb-3"><i class="bi bi-exclamation-triangle me-2"></i>{{ session('error') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
@endif

{{-- Summary KPIs --}}
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card h-100">
            <div class="card-body py-3">
                <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#64748b;font-weight:600;">Total Instances</div>
                <div style="font-size:24px;font-weight:700;color:#0f172a;margin-top:4px;">{{ $stats['total'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card h-100">
            <div class="card-body py-3">
                <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#64748b;font-weight:600;">Active</div>
                <div style="font-size:24px;font-weight:700;color:#0f172a;margin-top:4px;">{{ $stats['active'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card h-100">
            <div class="card-body py-3">
                <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#64748b;font-weight:600;">Authorized</div>
                <div style="font-size:24px;font-weight:700;color:#16a34a;margin-top:4px;">{{ $stats['authorized'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card h-100">
            <div class="card-body py-3">
                <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#64748b;font-weight:600;">Sent Today</div>
                <div style="font-size:24px;font-weight:700;color:#2563eb;margin-top:4px;">{{ number_format($stats['sent_today']) }}</div>
            </div>
        </div>
    </div>
</div>

{{-- Channel filter pills --}}
<div class="d-flex gap-2 mb-3 flex-wrap">
    <a href="{{ route('green-api-instances.index') }}" class="btn btn-sm {{ empty($channel) ? 'btn-primary' : 'btn-outline-primary' }}">All Channels</a>
    @foreach(config('green_api.channels', []) as $key => $label)
        <a href="{{ route('green-api-instances.index', ['channel' => $key]) }}" class="btn btn-sm {{ $channel === $key ? 'btn-primary' : 'btn-outline-primary' }}">{{ $label }}</a>
    @endforeach
</div>

<div class="card">
    <div class="card-body p-0">
        @if($instances->isEmpty())
            <div class="text-center py-5">
                <i class="bi bi-whatsapp" style="font-size:34px;color:#94a3b8;"></i>
                <h6 class="mt-3 mb-1" style="font-weight:600;">No GREEN-API instances added yet</h6>
                <p class="text-muted mb-3" style="font-size:13px;">Connect your WhatsApp, Telegram, or MAX instance to launch campaigns and receive replies in Unibox.</p>
                <a href="{{ route('green-api-instances.create') }}" class="btn btn-primary btn-sm">
                    <i class="bi bi-plus-lg me-1"></i>Add Your First Instance
                </a>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Instance</th>
                            <th>Channel</th>
                            <th>Status</th>
                            <th>Daily Quota</th>
                            <th>Throttle Delay</th>
                            <th>Last Synced</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($instances as $inst)
                            @php
                                $statusColor = match($inst->status) {
                                    'authorized' => 'success',
                                    'notAuthorized', 'starting' => 'warning',
                                    'blocked' => 'danger',
                                    default => 'secondary',
                                };
                                $sentToday = $inst->sentTodayCount();
                                $cap = $inst->effectiveDailyLimit();
                                [$minD, $maxD] = $inst->effectiveDelayRange();
                            @endphp
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="fw-semibold" style="color:#0f172a;">{{ $inst->name }}</span>
                                        @if($inst->is_default)
                                            <span class="badge bg-dark">Default</span>
                                        @endif
                                        @if(!$inst->is_active)
                                            <span class="badge bg-secondary">Paused</span>
                                        @endif
                                    </div>
                                    <div style="font-size:12px;color:#64748b;">
                                        ID: <code>{{ $inst->id_instance }}</code>
                                        @if($inst->phone_number) &middot; {{ $inst->phone_number }} @endif
                                    </div>
                                </td>
                                <td>
                                    <span class="badge {{ $inst->channel === 'whatsapp' ? 'bg-success' : ($inst->channel === 'telegram' ? 'bg-info' : 'bg-dark') }}">
                                        <i class="bi {{ $inst->channel_icon }} me-1"></i>{{ $inst->channel_label }}
                                    </span>
                                </td>
                                <td>
                                    <span class="badge bg-{{ $statusColor }}">{{ $inst->status }}</span>
                                    @if($inst->status_checked_at)
                                        <div style="font-size:11px;color:#94a3b8;">{{ $inst->status_checked_at->diffForHumans() }}</div>
                                    @endif
                                </td>
                                <td>
                                    <span class="fw-medium">{{ $sentToday }}</span> / {{ $cap ?? '∞' }}
                                    <div style="font-size:11px;color:#94a3b8;">Total: {{ number_format($inst->messages_sent) }}</div>
                                </td>
                                <td>
                                    <span style="font-size:12px;color:#334155;">{{ $minD }}s – {{ $maxD }}s</span>
                                </td>
                                <td>
                                    <span style="font-size:12px;color:#94a3b8;">{{ $inst->last_synced_at ? $inst->last_synced_at->diffForHumans() : 'Never' }}</span>
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex gap-1">
                                        <a href="{{ route('green-api-instances.show', $inst) }}" class="btn btn-sm btn-outline-primary" title="Manage / QR / Test">
                                            <i class="bi bi-qr-code"></i> Manage
                                        </a>
                                        <form action="{{ route('green-api-instances.status', $inst) }}" method="POST" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-outline-primary" title="Check Live Status">
                                                <i class="bi bi-arrow-repeat"></i>
                                            </button>
                                        </form>
                                        <a href="{{ route('green-api-instances.edit', $inst) }}" class="btn btn-sm btn-outline-primary" title="Edit">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                        <form action="{{ route('green-api-instances.destroy', $inst) }}" method="POST" class="d-inline" onsubmit="return confirm('Delete this GREEN-API instance?')">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
