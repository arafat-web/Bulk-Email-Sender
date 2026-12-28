@extends('layouts.app')

@section('title', $instance->name.' - GREEN-API')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('home') }}">Dashboard</a></li>
    <li class="breadcrumb-item"><a href="{{ route('green-api-instances.index') }}">Channel Instances</a></li>
    <li class="breadcrumb-item active">{{ $instance->name }}</li>
@endsection

@section('content')
@php
    $statusColor = match($instance->status) {
        'authorized' => 'success',
        'notAuthorized', 'starting' => 'warning',
        'blocked' => 'danger',
        default => 'secondary',
    };
    [$minD, $maxD] = $instance->effectiveDelayRange();
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-center mb-4" style="gap:12px;">
    <div>
        <div class="d-flex align-items-center gap-2">
            <h1 style="font-size:20px;font-weight:600;margin:0;">{{ $instance->name }}</h1>
            <span class="badge bg-dark"><i class="bi {{ $instance->channel_icon }} me-1"></i>{{ $instance->channel_label }}</span>
            <span class="badge bg-{{ $statusColor }}">{{ $instance->status }}</span>
            @if($instance->is_default)<span class="badge bg-primary">Default</span>@endif
        </div>
        <p style="font-size:13px;color:#64748b;margin:2px 0 0;">
            idInstance: <code>{{ $instance->id_instance }}</code> &middot; API: <code>{{ $instance->api_url }}</code>
        </p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <form action="{{ route('green-api-instances.status', $instance) }}" method="POST">@csrf
            <button class="btn btn-primary btn-sm"><i class="bi bi-arrow-repeat me-1"></i>Check Status</button>
        </form>
        <form action="{{ route('green-api-instances.poll', $instance) }}" method="POST">@csrf
            <button class="btn btn-outline-primary btn-sm"><i class="bi bi-cloud-download me-1"></i>Poll Queue</button>
        </form>
        @if(!$instance->is_default)
            <form action="{{ route('green-api-instances.set-default', $instance) }}" method="POST">@csrf
                <button class="btn btn-outline-primary btn-sm">Set Default</button>
            </form>
        @endif
        <a href="{{ route('green-api-instances.edit', $instance) }}" class="btn btn-outline-primary btn-sm"><i class="bi bi-pencil me-1"></i>Edit</a>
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

<div class="row g-3">
    {{-- Left Column: Connection, QR & Webhook --}}
    <div class="col-lg-6">
        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title"><i class="bi bi-qr-code me-2"></i>Connect Device</h5>
                <button type="button" class="btn btn-sm btn-primary" id="btnLoadQr">
                    <i class="bi bi-qr-code-scan me-1"></i>Load QR Code
                </button>
            </div>
            <div class="card-body text-center">
                <div id="qrBox" class="py-3 text-muted" style="font-size:13px;">
                    Click <strong>Load QR Code</strong> to scan with your {{ $instance->channel_label }} mobile app.
                </div>
                <hr>
                <form action="{{ route('green-api-instances.link-phone', $instance) }}" method="POST" class="row g-2 align-items-end text-start">
                    @csrf
                    <div class="col-8">
                        <label class="form-label mb-1">Or link by phone number</label>
                        <input type="text" name="phone" class="form-control form-control-sm" value="{{ $instance->phone_number }}" placeholder="+8801712345678" required>
                    </div>
                    <div class="col-4">
                        <button type="submit" class="btn btn-outline-primary btn-sm w-100">Get Code</button>
                    </div>
                </form>
                <div class="d-flex gap-2 justify-content-center mt-3 pt-3 border-top">
                    <form action="{{ route('green-api-instances.reboot', $instance) }}" method="POST">@csrf
                        <button class="btn btn-sm btn-outline-primary" onclick="return confirm('Reboot this GREEN-API instance?')"><i class="bi bi-bootstrap-reboot me-1"></i>Reboot</button>
                    </form>
                    <form action="{{ route('green-api-instances.toggle-active', $instance) }}" method="POST">@csrf
                        <button class="btn btn-sm btn-outline-warning">{{ $instance->is_active ? 'Pause' : 'Activate' }}</button>
                    </form>
                    <form action="{{ route('green-api-instances.logout', $instance) }}" method="POST">@csrf
                        <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Log out this device from GREEN-API?')"><i class="bi bi-box-arrow-right me-1"></i>Logout</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title"><i class="bi bi-webhook me-2"></i>Webhook &amp; Polling</h5>
                <form action="{{ route('green-api-instances.configure-webhook', $instance) }}" method="POST">@csrf
                    <button class="btn btn-sm btn-outline-primary">Push to GREEN-API</button>
                </form>
            </div>
            <div class="card-body">
                <label class="form-label">Webhook Endpoint URL</label>
                <div class="input-group input-group-sm mb-2">
                    <input type="text" id="webhookUrlInput" class="form-control font-monospace" value="{{ $instance->webhook_url }}" readonly>
                    <button class="btn btn-outline-primary" type="button" onclick="navigator.clipboard.writeText(document.getElementById('webhookUrlInput').value);this.textContent='Copied!'">Copy</button>
                </div>
                <p class="text-muted mb-0" style="font-size:12px;">
                    For live public domains, click <strong>Push to GREEN-API</strong> for real-time delivery receipts &amp; Unibox replies.
                    On local/shared hosting without public webhooks, the scheduler automatically runs <code>php artisan green-api:poll</code> every minute.
                </p>
            </div>
        </div>
    </div>

    {{-- Right Column: Stats & Test Send --}}
    <div class="col-lg-6">
        <div class="card mb-3">
            <div class="card-header"><h5 class="card-title">Quota &amp; Throttling</h5></div>
            <div class="card-body">
                <div class="row g-3 text-center">
                    <div class="col-4">
                        <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Sent Today</div>
                        <div style="font-size:20px;font-weight:700;">{{ $instance->sentTodayCount() }} / {{ $instance->effectiveDailyLimit() ?? '∞' }}</div>
                    </div>
                    <div class="col-4">
                        <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Total Sent</div>
                        <div style="font-size:20px;font-weight:700;">{{ number_format($instance->messages_sent) }}</div>
                    </div>
                    <div class="col-4">
                        <div style="font-size:11px;color:#64748b;text-transform:uppercase;">Delay Range</div>
                        <div style="font-size:20px;font-weight:700;">{{ $minD }}–{{ $maxD }}s</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header"><h5 class="card-title"><i class="bi bi-send me-2"></i>Send Test Message</h5></div>
            <div class="card-body">
                <form action="{{ route('green-api-instances.test-send', $instance) }}" method="POST">
                    @csrf
                    <div class="mb-2">
                        <label class="form-label">Recipient Phone (with country code)</label>
                        <input type="text" name="phone" class="form-control form-control-sm" placeholder="+8801712345678" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Message</label>
                        <textarea name="message" rows="3" class="form-control form-control-sm" required>Hello! This is a test message from BulkMailer GREEN-API integration.</textarea>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-send me-1"></i>Send Test</button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title">Recent Activity</h5>
                <a href="{{ route('unibox.index', ['channel' => $instance->channel, 'instance_id' => $instance->id]) }}" style="font-size:12px;">Open in Unibox →</a>
            </div>
            <div class="card-body p-0">
                @if($recentMessages->isEmpty())
                    <div class="text-center py-4 text-muted" style="font-size:13px;">No messages logged for this instance yet.</div>
                @else
                    <div class="list-group list-group-flush">
                        @foreach($recentMessages as $m)
                            <div class="list-group-item py-2 px-3">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div class="fw-medium" style="font-size:12.5px;">
                                        <span class="badge {{ $m->direction === 'inbound' ? 'bg-info' : 'bg-dark' }} me-1">{{ $m->direction }}</span>
                                        {{ $m->direction === 'inbound' ? ($m->from_name ?: $m->from_email) : $m->to_email }}
                                    </div>
                                    <small class="text-muted">{{ $m->received_at?->diffForHumans() }}</small>
                                </div>
                                <div class="text-truncate text-muted mt-1" style="font-size:12px;">{{ $m->snippet }}</div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.getElementById('btnLoadQr')?.addEventListener('click', async function () {
    const box = document.getElementById('qrBox');
    box.innerHTML = '<div class="spinner-border spinner-border-sm text-dark me-2"></div>Fetching QR code...';

    try {
        const res = await fetch(@json(route('green-api-instances.qr', $instance)));
        const data = await res.json();
        if (!data.ok) {
            box.innerHTML = '<div class="text-danger">' + (data.error || 'Failed to load QR') + '</div>';
            return;
        }
        if (data.type === 'qrCode' && data.message) {
            box.innerHTML = '<img src="data:image/png;base64,' + data.message + '" alt="QR Code" style="max-width:240px;border:1px solid #e2e8f0;border-radius:10px;padding:8px;background:#fff;">' +
                '<div class="text-muted mt-2" style="font-size:12px;">Scan in your app, then click <strong>Check Status</strong> above.</div>';
        } else if (data.type === 'alreadyLogged') {
            box.innerHTML = '<div class="text-success fw-semibold"><i class="bi bi-check-circle me-1"></i>Device is already authorized!</div>';
        } else {
            box.innerHTML = '<div class="text-muted">' + (data.message || data.type || 'No QR returned') + '</div>';
        }
    } catch (e) {
        box.innerHTML = '<div class="text-danger">Network error while fetching QR code.</div>';
    }
});
</script>
@endpush
