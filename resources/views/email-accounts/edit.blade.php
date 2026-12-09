@extends('layouts.app')

@section('title', 'Edit Email Account - BulkMailer')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('home') }}">Dashboard</a></li>
    <li class="breadcrumb-item"><a href="{{ route('email-accounts.index') }}">Email Accounts</a></li>
    <li class="breadcrumb-item active">Edit</li>
@endsection

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center mb-4" style="gap:12px;">
    <div>
        <h1 style="font-size:20px;font-weight:600;margin:0;letter-spacing:-0.3px;">Edit: {{ $emailAccount->name }}</h1>
        <p style="font-size:13px;color:#64748b;margin:2px 0 0;">{{ number_format($emailAccount->emails_sent) }} sent &middot; {{ $emailAccount->is_active ? 'Active' : 'Inactive' }}</p>
    </div>
    <a href="{{ route('email-accounts.index') }}" class="btn btn-outline-primary btn-sm">Back</a>
</div>

<div class="row g-3">
    <div class="col-12 col-lg-8">
        <div class="card">
            <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;">
                <h5 class="card-title">Account Configuration</h5>
                @if($emailAccount->is_default)
                    <span class="badge" style="background:#0f172a;color:#fff;font-size:11px;">Default</span>
                @endif
            </div>
            <div class="card-body">
                <form action="{{ route('email-accounts.update', $emailAccount) }}" method="POST">
                    @csrf @method('PUT')

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="name" class="form-label">Account Name <span style="color:#ef4444;">*</span></label>
                            <input type="text" class="form-control @error('name') is-invalid @enderror" id="name" name="name" value="{{ old('name', $emailAccount->name) }}" required>
                            @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="email" class="form-label">Email Address <span style="color:#ef4444;">*</span></label>
                            <input type="email" class="form-control @error('email') is-invalid @enderror" id="email" name="email" value="{{ old('email', $emailAccount->email) }}" required>
                            @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12">
                            <label for="from_name" class="form-label">From Name <span style="color:#ef4444;">*</span></label>
                            <input type="text" class="form-control @error('from_name') is-invalid @enderror" id="from_name" name="from_name" value="{{ old('from_name', $emailAccount->from_name) }}" required>
                            @error('from_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    <hr style="border-color:#e2e8f0;margin:20px 0;">

                    <h6 style="font-size:13px;font-weight:600;color:#0f172a;margin-bottom:12px;">SMTP Settings</h6>

                    <div class="row g-3">
                        <div class="col-md-8">
                            <label for="smtp_host" class="form-label">SMTP Host <span style="color:#ef4444;">*</span></label>
                            <input type="text" class="form-control @error('smtp_host') is-invalid @enderror" id="smtp_host" name="smtp_host" value="{{ old('smtp_host', $emailAccount->smtp_host) }}" required>
                            @error('smtp_host')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="smtp_port" class="form-label">Port <span style="color:#ef4444;">*</span></label>
                            <input type="number" class="form-control @error('smtp_port') is-invalid @enderror" id="smtp_port" name="smtp_port" value="{{ old('smtp_port', $emailAccount->smtp_port) }}" min="1" max="65535" required>
                            @error('smtp_port')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="smtp_username" class="form-label">Username <span style="color:#ef4444;">*</span></label>
                            <input type="text" class="form-control @error('smtp_username') is-invalid @enderror" id="smtp_username" name="smtp_username" value="{{ old('smtp_username', $emailAccount->smtp_username) }}" required>
                            @error('smtp_username')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="smtp_password" class="form-label">Password</label>
                            <input type="password" class="form-control @error('smtp_password') is-invalid @enderror" id="smtp_password" name="smtp_password" placeholder="Leave blank to keep current">
                            <div style="font-size:11px;color:#94a3b8;margin-top:2px;">Leave blank to keep current password</div>
                            @error('smtp_password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label for="smtp_encryption" class="form-label">Encryption <span style="color:#ef4444;">*</span></label>
                            <select class="form-select @error('smtp_encryption') is-invalid @enderror" id="smtp_encryption" name="smtp_encryption" required>
                                <option value="tls" {{ old('smtp_encryption', $emailAccount->smtp_encryption) == 'tls' ? 'selected' : '' }}>TLS</option>
                                <option value="ssl" {{ old('smtp_encryption', $emailAccount->smtp_encryption) == 'ssl' ? 'selected' : '' }}>SSL</option>
                                <option value="none" {{ old('smtp_encryption', $emailAccount->smtp_encryption) == 'none' ? 'selected' : '' }}>None</option>
                            </select>
                            @error('smtp_encryption')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12">
                            <label for="notes" class="form-label">Notes</label>
                            <textarea class="form-control @error('notes') is-invalid @enderror" id="notes" name="notes" rows="2" placeholder="Optional notes...">{{ old('notes', $emailAccount->notes) }}</textarea>
                            @error('notes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    <hr style="border-color:#e2e8f0;margin:20px 0;">

                    <h6 style="font-size:13px;font-weight:600;color:#0f172a;margin-bottom:4px;">Sending Limits, Randomized Throttle &amp; Warmup</h6>
                    <p style="font-size:12px;color:#64748b;margin-bottom:12px;">Protect inbox reputation with daily caps, random send delays (e.g., 60–180s), and automated warmup.</p>

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label for="daily_limit" class="form-label">Daily Sending Limit</label>
                            <input type="number" class="form-control @error('daily_limit') is-invalid @enderror" id="daily_limit" name="daily_limit" value="{{ old('daily_limit', $emailAccount->daily_limit) }}" min="1" max="10000" placeholder="e.g. 50 (blank = unlimited)">
                            @error('daily_limit')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="min_delay_seconds" class="form-label">Random Delay Min (sec)</label>
                            <input type="number" class="form-control @error('min_delay_seconds') is-invalid @enderror" id="min_delay_seconds" name="min_delay_seconds" value="{{ old('min_delay_seconds', $emailAccount->min_delay_seconds) }}" min="0" max="3600" placeholder="e.g. 60">
                            @error('min_delay_seconds')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="max_delay_seconds" class="form-label">Random Delay Max (sec)</label>
                            <input type="number" class="form-control @error('max_delay_seconds') is-invalid @enderror" id="max_delay_seconds" name="max_delay_seconds" value="{{ old('max_delay_seconds', $emailAccount->max_delay_seconds) }}" min="0" max="3600" placeholder="e.g. 180">
                            @error('max_delay_seconds')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12">
                            <input type="hidden" name="warmup_enabled" value="0">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="warmup_enabled" name="warmup_enabled" value="1" {{ old('warmup_enabled', $emailAccount->warmup_enabled) ? 'checked' : '' }}>
                                <label class="form-check-label fw-medium" for="warmup_enabled">Enable Automated Email Warmup (daily ramp-up + peer exchanges)</label>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label for="warmup_start_limit" class="form-label">Day 1 Limit</label>
                            <input type="number" class="form-control" id="warmup_start_limit" name="warmup_start_limit" value="{{ old('warmup_start_limit', $emailAccount->warmup_start_limit ?? 5) }}" min="1" max="500">
                        </div>
                        <div class="col-md-3">
                            <label for="warmup_daily_increment" class="form-label">Daily +Increment</label>
                            <input type="number" class="form-control" id="warmup_daily_increment" name="warmup_daily_increment" value="{{ old('warmup_daily_increment', $emailAccount->warmup_daily_increment ?? 5) }}" min="0" max="200">
                        </div>
                        <div class="col-md-3">
                            <label for="warmup_max_limit" class="form-label">Warmup Max/Day</label>
                            <input type="number" class="form-control" id="warmup_max_limit" name="warmup_max_limit" value="{{ old('warmup_max_limit', $emailAccount->warmup_max_limit ?? 50) }}" min="1" max="5000">
                        </div>
                        <div class="col-md-3">
                            <label for="warmup_reply_rate" class="form-label">Reply Rate (%)</label>
                            <input type="number" class="form-control" id="warmup_reply_rate" name="warmup_reply_rate" value="{{ old('warmup_reply_rate', $emailAccount->warmup_reply_rate ?? 30) }}" min="0" max="100">
                        </div>
                    </div>

                    <hr style="border-color:#e2e8f0;margin:20px 0;">

                    <h6 style="font-size:13px;font-weight:600;color:#0f172a;margin-bottom:4px;">IMAP Settings — Unibox, Warmup Auto-Reply &amp; Bounce Monitoring (Optional)</h6>
                    <p style="font-size:12px;color:#64748b;margin-bottom:12px;">Configure to pull replies into <strong>Unibox</strong>, auto-reply to warmup emails, and detect bounces.</p>

                    <div class="row g-3">
                        <div class="col-md-8">
                            <label for="imap_host" class="form-label">IMAP Host</label>
                            <input type="text" class="form-control @error('imap_host') is-invalid @enderror" id="imap_host" name="imap_host" value="{{ old('imap_host', $emailAccount->imap_host) }}" placeholder="imap.gmail.com or mail.yourdomain.com">
                            @error('imap_host')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="imap_port" class="form-label">IMAP Port</label>
                            <input type="number" class="form-control @error('imap_port') is-invalid @enderror" id="imap_port" name="imap_port" value="{{ old('imap_port', $emailAccount->imap_port ?: 993) }}" min="1" max="65535">
                            @error('imap_port')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="imap_encryption" class="form-label">IMAP Encryption</label>
                            <select class="form-select @error('imap_encryption') is-invalid @enderror" id="imap_encryption" name="imap_encryption">
                                <option value="ssl" {{ old('imap_encryption', $emailAccount->imap_encryption ?: 'ssl') == 'ssl' ? 'selected' : '' }}>SSL (993)</option>
                                <option value="tls" {{ old('imap_encryption', $emailAccount->imap_encryption) == 'tls' ? 'selected' : '' }}>STARTTLS (143)</option>
                                <option value="none" {{ old('imap_encryption', $emailAccount->imap_encryption) == 'none' ? 'selected' : '' }}>None</option>
                            </select>
                            @error('imap_encryption')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="imap_username" class="form-label">IMAP Username</label>
                            <input type="text" class="form-control @error('imap_username') is-invalid @enderror" id="imap_username" name="imap_username" value="{{ old('imap_username', $emailAccount->imap_username) }}" placeholder="Defaults to SMTP username">
                            @error('imap_username')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label for="imap_password" class="form-label">IMAP Password</label>
                            <input type="password" class="form-control @error('imap_password') is-invalid @enderror" id="imap_password" name="imap_password" placeholder="Leave blank to keep current">
                            @error('imap_password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    <div class="d-flex justify-content-end gap-2 mt-4">
                        <a href="{{ route('email-accounts.index') }}" class="btn btn-outline-primary">Cancel</a>
                        <button type="submit" class="btn btn-primary">Update Account</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-4">
        <div class="card">
            <div class="card-header"><h5 class="card-title">Stats</h5></div>
            <div class="card-body">
                <div class="row g-3 text-center">
                    <div class="col-6">
                        <div style="font-size:22px;font-weight:600;color:#0f172a;">{{ number_format($emailAccount->emails_sent) }}</div>
                        <div style="font-size:11px;color:#94a3b8;">Emails Sent</div>
                    </div>
                    <div class="col-6">
                        <div style="font-size:22px;font-weight:600;color:#0f172a;">{{ $emailAccount->is_active ? 'Active' : 'Inactive' }}</div>
                        <div style="font-size:11px;color:#94a3b8;">Status</div>
                    </div>
                    <div class="col-6">
                        <div style="font-size:22px;font-weight:600;color:#0f172a;">{{ $emailAccount->created_at->format('M Y') }}</div>
                        <div style="font-size:11px;color:#94a3b8;">Created</div>
                    </div>
                    <div class="col-6">
                        <div style="font-size:22px;font-weight:600;color:#0f172a;">{{ $emailAccount->last_used_at ? $emailAccount->last_used_at->diffForHumans() : 'Never' }}</div>
                        <div style="font-size:11px;color:#94a3b8;">Last Used</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
