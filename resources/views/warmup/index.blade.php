@extends('layouts.app')

@section('title', 'Email Warmup & Limits - BulkMailer')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('home') }}">Dashboard</a></li>
    <li class="breadcrumb-item active">Email Warmup</li>
@endsection

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center mb-4" style="gap:12px;">
    <div>
        <h1 style="font-size:20px;font-weight:600;margin:0;letter-spacing:-0.3px;">Automated Email Warmup &amp; Throttling</h1>
        <p style="font-size:13px;color:#64748b;margin:2px 0 0;">
            Automatically ramp up fresh inboxes, run peer-to-peer warmup exchanges, and enforce per-inbox daily limits &amp; random delays.
        </p>
    </div>
    <div class="d-flex gap-2">
        <form action="{{ route('warmup.run') }}" method="POST" class="d-inline">
            @csrf
            <button type="submit" class="btn btn-primary btn-sm">
                <i class="bi bi-play-fill me-1"></i>Run Warmup Cycle Now
            </button>
        </form>
        <a href="{{ route('email-accounts.create') }}" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i>Add Inbox
        </a>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show py-2 px-3" style="font-size:13px;">
        {{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif
@if(session('warning'))
    <div class="alert alert-warning alert-dismissible fade show py-2 px-3" style="font-size:13px;">
        {{ session('warning') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

{{-- Summary Stats --}}
<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
        <div class="card">
            <div class="card-body">
                <div style="font-size:12px;color:#64748b;">Warming Inboxes</div>
                <div style="font-size:24px;font-weight:700;color:#0f172a;">{{ $stats['warming_inboxes'] }} <span style="font-size:13px;font-weight:400;color:#94a3b8;">/ {{ $stats['total_inboxes'] }}</span></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card">
            <div class="card-body">
                <div style="font-size:12px;color:#64748b;">Warmup Sent Today</div>
                <div style="font-size:24px;font-weight:700;color:#0f172a;">{{ number_format($stats['sent_today']) }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card">
            <div class="card-body">
                <div style="font-size:12px;color:#64748b;">Auto-Replies Logged</div>
                <div style="font-size:24px;font-weight:700;color:#0f172a;">{{ number_format($stats['total_replied']) }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card">
            <div class="card-body">
                <div style="font-size:12px;color:#64748b;">Rescued From Spam</div>
                <div style="font-size:24px;font-weight:700;color:#0f172a;">{{ number_format($stats['rescued_from_spam']) }}</div>
            </div>
        </div>
    </div>
</div>

{{-- Per-Inbox Warmup & Throttle Table --}}
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="card-title mb-0">Connected Inboxes</h5>
        <span style="font-size:12px;color:#64748b;">Cron runs hourly via <code>email:run-warmup</code> &amp; auto-replies via IMAP sync</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0" style="font-size:12.5px;">
            <thead class="table-light">
                <tr>
                    <th>Inbox</th>
                    <th>Warmup Status</th>
                    <th>Ramp-Up Progress</th>
                    <th>Today’s Sends / Cap</th>
                    <th>Random Delay</th>
                    <th>IMAP</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($accounts as $acc)
                    @php
                        $sentToday = $acc->sentTodayCount();
                        $effectiveCap = $acc->effectiveDailyLimit();
                        $warmupSent = (int) ($warmupSentTodayByAccount[$acc->id] ?? 0);
                        $progress = $acc->warmupProgressPercent();
                        $delayRange = $acc->effectiveDelayRange();
                    @endphp
                    <tr>
                        <td>
                            <div style="font-weight:600;color:#0f172a;">{{ $acc->name }}</div>
                            <div style="font-size:12px;color:#64748b;">{{ $acc->email }}</div>
                        </td>
                        <td>
                            @if($acc->warmup_enabled)
                                <span class="badge bg-success">Warming &middot; Day {{ $acc->warmupDayNumber() }}</span>
                            @else
                                <span class="badge bg-secondary">Off</span>
                            @endif
                        </td>
                        <td style="min-width:130px;">
                            @if($acc->warmup_enabled)
                                <div class="d-flex justify-content-between" style="font-size:11px;color:#475569;">
                                    <span>Cap: {{ $acc->warmupDailyLimit() }}/day</span>
                                    <span>{{ $progress }}%</span>
                                </div>
                                <div class="progress mt-1" style="height:6px;">
                                    <div class="progress-bar bg-dark" style="width:{{ $progress }}%"></div>
                                </div>
                                <div style="font-size:11px;color:#94a3b8;margin-top:2px;">
                                    +{{ $acc->warmup_daily_increment }}/day &rarr; {{ $acc->warmup_max_limit }}/day &middot; {{ $acc->warmup_reply_rate }}% reply
                                </div>
                            @else
                                <span style="font-size:12px;color:#94a3b8;">Not warming</span>
                            @endif
                        </td>
                        <td>
                            <span style="font-weight:600;">{{ $sentToday }}</span>
                            <span style="color:#64748b;">/ {{ $effectiveCap !== null ? $effectiveCap : 'Unlimited' }}</span>
                            @if($warmupSent > 0)
                                <div style="font-size:11px;color:#64748b;">{{ $warmupSent }} warmup today</div>
                            @endif
                        </td>
                        <td>
                            @if($delayRange)
                                <span class="badge bg-light text-dark border">{{ $delayRange[0] }}s – {{ $delayRange[1] }}s</span>
                            @else
                                <span style="font-size:12px;color:#64748b;">Fixed ({{ config('email_sender.rate_per_minute', 6) }}/min)</span>
                            @endif
                        </td>
                        <td>
                            @if($acc->hasImapConfigured())
                                <span class="badge bg-light text-success border border-success-subtle">Connected</span>
                            @else
                                <span class="badge bg-light text-muted border">Not Set</span>
                            @endif
                        </td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <form action="{{ route('warmup.toggle', $acc) }}" method="POST">
                                    @csrf
                                    <button type="submit" class="btn btn-sm px-2 py-1 {{ $acc->warmup_enabled ? 'btn-outline-warning' : 'btn-outline-success' }}">
                                        {{ $acc->warmup_enabled ? 'Pause' : 'Enable' }}
                                    </button>
                                </form>
                                <button type="button" class="btn btn-sm px-2 py-1 btn-outline-primary" data-bs-toggle="modal" data-bs-target="#warmupModal{{ $acc->id }}">
                                    Configure
                                </button>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center py-4 text-muted">No email accounts configured yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Per-Account Warmup & Throttle Settings Modals --}}
@foreach($accounts as $acc)
    <div class="modal fade" id="warmupModal{{ $acc->id }}" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <form action="{{ route('warmup.settings', $acc) }}" method="POST">
                    @csrf @method('PUT')
                    <div class="modal-header">
                        <h5 class="modal-title" style="font-size:15px;">Warmup &amp; Throttle: {{ $acc->email }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="form-check form-switch mb-3">
                            <input class="form-check-input" type="checkbox" id="we{{ $acc->id }}" name="warmup_enabled" value="1" {{ $acc->warmup_enabled ? 'checked' : '' }}>
                            <label class="form-check-label fw-semibold" for="we{{ $acc->id }}">Enable Automated Warmup</label>
                        </div>
                        <div class="row g-3">
                            <div class="col-6">
                                <label class="form-label">Day 1 Start Limit</label>
                                <input type="number" name="warmup_start_limit" class="form-control form-control-sm" value="{{ $acc->warmup_start_limit ?? 5 }}" min="1" max="500" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label">Daily Ramp Increment</label>
                                <input type="number" name="warmup_daily_increment" class="form-control form-control-sm" value="{{ $acc->warmup_daily_increment ?? 5 }}" min="0" max="200" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label">Warmup Max Daily Cap</label>
                                <input type="number" name="warmup_max_limit" class="form-control form-control-sm" value="{{ $acc->warmup_max_limit ?? 50 }}" min="1" max="5000" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label">Auto-Reply Rate (%)</label>
                                <input type="number" name="warmup_reply_rate" class="form-control form-control-sm" value="{{ $acc->warmup_reply_rate ?? 30 }}" min="0" max="100" required>
                            </div>
                            <div class="col-12"><hr class="my-1"></div>
                            <div class="col-12">
                                <label class="form-label">Hard Daily Sending Limit (All Emails)</label>
                                <input type="number" name="daily_limit" class="form-control form-control-sm" value="{{ $acc->daily_limit }}" min="1" max="10000" placeholder="Leave blank for no extra cap">
                            </div>
                            <div class="col-6">
                                <label class="form-label">Random Delay Min (sec)</label>
                                <input type="number" name="min_delay_seconds" class="form-control form-control-sm" value="{{ $acc->min_delay_seconds }}" min="0" max="3600" placeholder="e.g. 60">
                            </div>
                            <div class="col-6">
                                <label class="form-label">Random Delay Max (sec)</label>
                                <input type="number" name="max_delay_seconds" class="form-control form-control-sm" value="{{ $acc->max_delay_seconds }}" min="0" max="3600" placeholder="e.g. 180">
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary btn-sm">Save Settings</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endforeach

{{-- Recent Warmup Activity Log --}}
<div class="card">
    <div class="card-header">
        <h5 class="card-title mb-0">Recent Warmup Activity</h5>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0" style="font-size:12px;">
            <thead class="table-light">
                <tr>
                    <th>From</th>
                    <th>To</th>
                    <th>Subject</th>
                    <th>Status</th>
                    <th>Spam Rescue</th>
                    <th>Time</th>
                </tr>
            </thead>
            <tbody>
                @forelse($recentLogs as $log)
                    <tr>
                        <td>{{ $log->fromAccount?->email ?? '—' }}</td>
                        <td>{{ $log->toAccount?->email ?? '—' }}</td>
                        <td class="text-truncate" style="max-width:240px;">{{ $log->subject }}</td>
                        <td>
                            @if($log->status === 'replied')
                                <span class="badge bg-success">Replied</span>
                            @elseif($log->status === 'sent')
                                <span class="badge bg-primary">Sent</span>
                            @elseif($log->status === 'queued')
                                <span class="badge bg-warning text-dark">Queued</span>
                            @else
                                <span class="badge bg-danger" title="{{ $log->error_message }}">Failed</span>
                            @endif
                        </td>
                        <td>
                            @if($log->moved_from_spam)
                                <span class="badge bg-info text-dark">Moved to Inbox</span>
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td style="color:#64748b;">{{ $log->created_at->diffForHumans() }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="text-center py-3 text-muted">No warmup activity yet. Enable warmup on 2+ inboxes and run a cycle.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
