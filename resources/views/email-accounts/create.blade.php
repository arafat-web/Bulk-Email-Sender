@extends('layouts.app')

@section('title', 'Add Email Account - BulkMailer')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('home') }}">Dashboard</a></li>
    <li class="breadcrumb-item"><a href="{{ route('email-accounts.index') }}">Email Accounts</a></li>
    <li class="breadcrumb-item active">Add</li>
@endsection

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center mb-4" style="gap:12px;">
    <div>
        <h1 style="font-size:20px;font-weight:600;margin:0;letter-spacing:-0.3px;">Add Email Account</h1>
        <p style="font-size:13px;color:#64748b;margin:2px 0 0;">Configure a new SMTP account for sending</p>
    </div>
    <a href="{{ route('email-accounts.index') }}" class="btn btn-outline-primary btn-sm">Back</a>
</div>

<div class="row g-3">
    <div class="col-12 col-lg-8">
        <div class="card">
            <div class="card-header"><h5 class="card-title">Account Configuration</h5></div>
            <div class="card-body">
                <form action="{{ route('email-accounts.store') }}" method="POST">
                    @csrf

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="name" class="form-label">Account Name <span style="color:#ef4444;">*</span></label>
                            <input type="text" class="form-control @error('name') is-invalid @enderror" id="name" name="name" value="{{ old('name') }}" placeholder="e.g. Main Marketing" required>
                            @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="email" class="form-label">Email Address <span style="color:#ef4444;">*</span></label>
                            <input type="email" class="form-control @error('email') is-invalid @enderror" id="email" name="email" value="{{ old('email') }}" placeholder="sender@example.com" required>
                            @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12">
                            <label for="from_name" class="form-label">From Name <span style="color:#ef4444;">*</span></label>
                            <input type="text" class="form-control @error('from_name') is-invalid @enderror" id="from_name" name="from_name" value="{{ old('from_name') }}" placeholder="Your Company Name" required>
                            @error('from_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    <hr style="border-color:#e2e8f0;margin:20px 0;">

                    <h6 style="font-size:13px;font-weight:600;color:#0f172a;margin-bottom:12px;">SMTP Settings</h6>

                    <div class="row g-3">
                        <div class="col-md-8">
                            <label for="smtp_host" class="form-label">SMTP Host <span style="color:#ef4444;">*</span></label>
                            <input type="text" class="form-control @error('smtp_host') is-invalid @enderror" id="smtp_host" name="smtp_host" value="{{ old('smtp_host') }}" placeholder="smtp.gmail.com" required>
                            @error('smtp_host')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="smtp_port" class="form-label">Port <span style="color:#ef4444;">*</span></label>
                            <input type="number" class="form-control @error('smtp_port') is-invalid @enderror" id="smtp_port" name="smtp_port" value="{{ old('smtp_port', 587) }}" min="1" max="65535" required>
                            @error('smtp_port')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="smtp_username" class="form-label">Username <span style="color:#ef4444;">*</span></label>
                            <input type="text" class="form-control @error('smtp_username') is-invalid @enderror" id="smtp_username" name="smtp_username" value="{{ old('smtp_username') }}" placeholder="Usually your email address" required>
                            @error('smtp_username')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="smtp_password" class="form-label">Password <span style="color:#ef4444;">*</span></label>
                            <input type="password" class="form-control @error('smtp_password') is-invalid @enderror" id="smtp_password" name="smtp_password" placeholder="Email password or app password" required>
                            @error('smtp_password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="smtp_encryption" class="form-label">Encryption <span style="color:#ef4444;">*</span></label>
                            <select class="form-select @error('smtp_encryption') is-invalid @enderror" id="smtp_encryption" name="smtp_encryption" required>
                                <option value="tls" {{ old('smtp_encryption', 'tls') == 'tls' ? 'selected' : '' }}>TLS</option>
                                <option value="ssl" {{ old('smtp_encryption') == 'ssl' ? 'selected' : '' }}>SSL</option>
                                <option value="none" {{ old('smtp_encryption') == 'none' ? 'selected' : '' }}>None</option>
                            </select>
                            @error('smtp_encryption')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12">
                            <label for="notes" class="form-label">Notes</label>
                            <textarea class="form-control @error('notes') is-invalid @enderror" id="notes" name="notes" rows="2" placeholder="Optional notes...">{{ old('notes') }}</textarea>
                            @error('notes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    <hr style="border-color:#e2e8f0;margin:20px 0;">

                    <h6 style="font-size:13px;font-weight:600;color:#0f172a;margin-bottom:4px;">Sending Limits, Randomized Throttle &amp; Warmup</h6>
                    <p style="font-size:12px;color:#64748b;margin-bottom:12px;">Protect inbox reputation with daily caps, random send delays (e.g., 60–180s), and automated warmup.</p>

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label for="daily_limit" class="form-label">Daily Sending Limit</label>
                            <input type="number" class="form-control @error('daily_limit') is-invalid @enderror" id="daily_limit" name="daily_limit" value="{{ old('daily_limit') }}" min="1" max="10000" placeholder="e.g. 50 (blank = unlimited)">
                            @error('daily_limit')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="min_delay_seconds" class="form-label">Random Delay Min (sec)</label>
                            <input type="number" class="form-control @error('min_delay_seconds') is-invalid @enderror" id="min_delay_seconds" name="min_delay_seconds" value="{{ old('min_delay_seconds') }}" min="0" max="3600" placeholder="e.g. 60">
                            @error('min_delay_seconds')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="max_delay_seconds" class="form-label">Random Delay Max (sec)</label>
                            <input type="number" class="form-control @error('max_delay_seconds') is-invalid @enderror" id="max_delay_seconds" name="max_delay_seconds" value="{{ old('max_delay_seconds') }}" min="0" max="3600" placeholder="e.g. 180">
                            @error('max_delay_seconds')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="warmup_enabled" name="warmup_enabled" value="1" {{ old('warmup_enabled') ? 'checked' : '' }}>
                                <label class="form-check-label fw-medium" for="warmup_enabled">Enable Automated Email Warmup (daily ramp-up + peer exchanges)</label>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label for="warmup_start_limit" class="form-label">Day 1 Limit</label>
                            <input type="number" class="form-control" id="warmup_start_limit" name="warmup_start_limit" value="{{ old('warmup_start_limit', 5) }}" min="1" max="500">
                        </div>
                        <div class="col-md-3">
                            <label for="warmup_daily_increment" class="form-label">Daily +Increment</label>
                            <input type="number" class="form-control" id="warmup_daily_increment" name="warmup_daily_increment" value="{{ old('warmup_daily_increment', 5) }}" min="0" max="200">
                        </div>
                        <div class="col-md-3">
                            <label for="warmup_max_limit" class="form-label">Warmup Max/Day</label>
                            <input type="number" class="form-control" id="warmup_max_limit" name="warmup_max_limit" value="{{ old('warmup_max_limit', 50) }}" min="1" max="5000">
                        </div>
                        <div class="col-md-3">
                            <label for="warmup_reply_rate" class="form-label">Reply Rate (%)</label>
                            <input type="number" class="form-control" id="warmup_reply_rate" name="warmup_reply_rate" value="{{ old('warmup_reply_rate', 30) }}" min="0" max="100">
                        </div>
                    </div>

                    <hr style="border-color:#e2e8f0;margin:20px 0;">

                    <h6 style="font-size:13px;font-weight:600;color:#0f172a;margin-bottom:4px;">IMAP Settings — Unibox, Warmup Auto-Reply &amp; Bounce Monitoring (Optional)</h6>
                    <p style="font-size:12px;color:#64748b;margin-bottom:12px;">Configure to pull replies into <strong>Unibox</strong>, auto-reply to warmup emails, and detect bounces.</p>

                    <div class="row g-3">
                        <div class="col-md-8">
                            <label for="imap_host" class="form-label">IMAP Host</label>
                            <input type="text" class="form-control @error('imap_host') is-invalid @enderror" id="imap_host" name="imap_host" value="{{ old('imap_host') }}" placeholder="imap.gmail.com or mail.yourdomain.com">
                            @error('imap_host')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="imap_port" class="form-label">IMAP Port</label>
                            <input type="number" class="form-control @error('imap_port') is-invalid @enderror" id="imap_port" name="imap_port" value="{{ old('imap_port', 993) }}" min="1" max="65535">
                            @error('imap_port')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="imap_encryption" class="form-label">IMAP Encryption</label>
                            <select class="form-select @error('imap_encryption') is-invalid @enderror" id="imap_encryption" name="imap_encryption">
                                <option value="ssl" {{ old('imap_encryption', 'ssl') == 'ssl' ? 'selected' : '' }}>SSL (993)</option>
                                <option value="tls" {{ old('imap_encryption') == 'tls' ? 'selected' : '' }}>STARTTLS (143)</option>
                                <option value="none" {{ old('imap_encryption') == 'none' ? 'selected' : '' }}>None</option>
                            </select>
                            @error('imap_encryption')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="imap_username" class="form-label">IMAP Username</label>
                            <input type="text" class="form-control @error('imap_username') is-invalid @enderror" id="imap_username" name="imap_username" value="{{ old('imap_username') }}" placeholder="Defaults to SMTP username">
                            @error('imap_username')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="imap_password" class="form-label">IMAP Password</label>
                            <input type="password" class="form-control @error('imap_password') is-invalid @enderror" id="imap_password" name="imap_password" placeholder="Defaults to SMTP password">
                            @error('imap_password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    <div class="d-flex justify-content-end gap-2 mt-4">
                        <a href="{{ route('email-accounts.index') }}" class="btn btn-outline-primary">Cancel</a>
                        <button type="submit" class="btn btn-primary">Create Account</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-4">
        <div class="card">
            <div class="card-header"><h5 class="card-title">Quick Setup</h5></div>
            <div class="card-body">
                <p style="font-size:12px;color:#94a3b8;margin-bottom:12px;">Click a provider to pre-fill SMTP settings:</p>
                <div class="d-flex flex-column gap-2">
                    <button type="button" class="btn btn-outline-primary btn-sm w-100" onclick="fillTemplate('smtp.gmail.com','587','tls')">
                        <span style="font-weight:600;">Gmail</span> <span style="color:#94a3b8;">&mdash; smtp.gmail.com:587 (TLS)</span>
                    </button>
                    <button type="button" class="btn btn-outline-primary btn-sm w-100" onclick="fillTemplate('smtp-mail.outlook.com','587','tls')">
                        <span style="font-weight:600;">Outlook</span> <span style="color:#94a3b8;">&mdash; smtp-mail.outlook.com:587 (TLS)</span>
                    </button>
                    <button type="button" class="btn btn-outline-primary btn-sm w-100" onclick="fillTemplate('smtp.mail.yahoo.com','587','tls')">
                        <span style="font-weight:600;">Yahoo</span> <span style="color:#94a3b8;">&mdash; smtp.mail.yahoo.com:587 (TLS)</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
function fillTemplate(host, port, enc) {
    document.getElementById('smtp_host').value = host;
    document.getElementById('smtp_port').value = port;
    document.getElementById('smtp_encryption').value = enc;
}
</script>
@endpush
