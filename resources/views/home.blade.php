@extends('layouts.app')

@section('title', 'Dashboard - BulkMailer')

@section('breadcrumb')
    <li class="breadcrumb-item active">Dashboard</li>
@endsection

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center mb-4" style="gap:12px;">
    <div>
        <h1 style="font-size:20px;font-weight:600;margin:0;letter-spacing:-0.3px;">Welcome back, {{ auth()->user()->name }}</h1>
        <p style="font-size:13px;color:#64748b;margin:2px 0 0;">{{ date('l, F j, Y') }}</p>
    </div>
    <div class="card" style="padding:12px 18px;display:flex;align-items:center;gap:10px;flex-direction:row;white-space:nowrap;">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#64748b" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
        <span id="liveTime" style="font-size:17px;font-weight:600;color:#0f172a;font-variant-numeric:tabular-nums;"></span>
    </div>
</div>

<!-- Stat cards -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3 d-flex">
        <div class="card flex-fill d-flex flex-column">
            <div class="card-body d-flex flex-column" style="padding:18px 20px;">
                <div style="font-size:12px;color:#64748b;font-weight:500;margin-bottom:8px;">Total Campaigns</div>
                <div style="font-size:28px;font-weight:600;color:#0f172a;">{{ $total_time }}</div>
                <div style="font-size:11px;color:transparent;margin-top:4px;user-select:none;">—</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3 d-flex">
        <div class="card flex-fill d-flex flex-column">
            <div class="card-body d-flex flex-column" style="padding:18px 20px;">
                <div style="font-size:12px;color:#64748b;font-weight:500;margin-bottom:8px;">Campaign Emails</div>
                <div style="font-size:28px;font-weight:600;color:#0f172a;">{{ number_format($campaign_sent ?? 0) }}</div>
                <div style="font-size:11px;color:#94a3b8;margin-top:4px;">via Instant Campaign</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3 d-flex">
        <div class="card flex-fill d-flex flex-column" style="border-color:#e2e8f0;">
            <div class="card-body d-flex flex-column" style="padding:18px 20px;">
                <div style="font-size:12px;color:#64748b;font-weight:500;margin-bottom:8px;">Individual Emails</div>
                <div style="font-size:28px;font-weight:600;color:#0f172a;">{{ number_format($individual_sent ?? 0) }}</div>
                <div style="font-size:11px;color:#94a3b8;margin-top:4px;">via Individual send</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3 d-flex">
        <div class="card flex-fill d-flex flex-column">
            <div class="card-body d-flex flex-column" style="padding:18px 20px;">
                <div style="font-size:12px;color:#64748b;font-weight:500;margin-bottom:8px;">Total Sent</div>
                <div style="font-size:28px;font-weight:600;color:#0f172a;">{{ number_format($total_sent) }}</div>
                <div style="font-size:11px;color:#94a3b8;margin-top:4px;">Campaigns + Individual</div>
            </div>
        </div>
    </div>
</div>

<!-- Deliverability, Warmup & Unibox stats -->
<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3 d-flex">
        <a href="{{ route('unibox.index') }}" class="text-decoration-none flex-fill d-flex">
            <div class="card flex-fill dash-stat-link">
                <div class="card-body d-flex flex-column" style="padding:16px 20px;">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span style="font-size:12px;color:#64748b;font-weight:500;">Unibox Unread</span>
                        <i class="bi bi-inboxes" style="color:#64748b;font-size:14px;"></i>
                    </div>
                    <div style="font-size:24px;font-weight:600;color:#0f172a;">
                        {{ number_format($unibox_unread ?? 0) }}
                        @if(($unibox_unread ?? 0) > 0)
                            <span class="badge bg-primary align-middle ms-1" style="font-size:10px;">New</span>
                        @endif
                    </div>
                    <div style="font-size:11px;color:#94a3b8;margin-top:auto;padding-top:4px;">
                        {{ number_format($unibox_total ?? 0) }} replies &middot; {{ $imap_connected_inboxes ?? 0 }} IMAP active
                    </div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-lg-3 d-flex">
        <a href="{{ route('warmup.index') }}" class="text-decoration-none flex-fill d-flex">
            <div class="card flex-fill dash-stat-link">
                <div class="card-body d-flex flex-column" style="padding:16px 20px;">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span style="font-size:12px;color:#64748b;font-weight:500;">Warming Inboxes</span>
                        <i class="bi bi-fire" style="color:#d97706;font-size:14px;"></i>
                    </div>
                    <div style="font-size:24px;font-weight:600;color:#0f172a;">
                        {{ $warming_inboxes ?? 0 }} <span style="font-size:13px;font-weight:400;color:#94a3b8;">/ {{ $active_inboxes ?? 0 }}</span>
                    </div>
                    <div style="font-size:11px;color:#94a3b8;margin-top:auto;padding-top:4px;">
                        {{ number_format($warmup_sent_today ?? 0) }} today &middot; {{ number_format($warmup_replied_total ?? 0) }} auto-replied
                    </div>
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-lg-3 d-flex">
        <a href="{{ route('email-accounts.index') }}" class="text-decoration-none flex-fill d-flex">
            <div class="card flex-fill dash-stat-link">
                <div class="card-body d-flex flex-column" style="padding:16px 20px;">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span style="font-size:12px;color:#64748b;font-weight:500;">Daily Send Quota</span>
                        <i class="bi bi-speedometer2" style="color:#64748b;font-size:14px;"></i>
                    </div>
                    <div style="font-size:24px;font-weight:600;color:#0f172a;">
                        {{ number_format($quota_sent_today ?? 0) }}
                        <span style="font-size:13px;font-weight:400;color:#94a3b8;">/ {{ $quota_daily_cap ? number_format($quota_daily_cap) : 'Unlimited' }}</span>
                    </div>
                    @if(!empty($quota_daily_cap))
                        <div class="progress mt-2" style="height:5px;">
                            <div class="progress-bar bg-dark" style="width:{{ $quota_used_pct ?? 0 }}%"></div>
                        </div>
                    @else
                        <div style="font-size:11px;color:#94a3b8;margin-top:auto;padding-top:4px;">
                            Across {{ $active_inboxes ?? 0 }} active inbox(es)
                        </div>
                    @endif
                </div>
            </div>
        </a>
    </div>
    <div class="col-6 col-lg-3 d-flex">
        <a href="{{ route('warmup.index') }}" class="text-decoration-none flex-fill d-flex">
            <div class="card flex-fill dash-stat-link">
                <div class="card-body d-flex flex-column" style="padding:16px 20px;">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span style="font-size:12px;color:#64748b;font-weight:500;">Random Throttling</span>
                        <i class="bi bi-shuffle" style="color:#64748b;font-size:14px;"></i>
                    </div>
                    <div style="font-size:24px;font-weight:600;color:#0f172a;">
                        {{ $randomized_inboxes ?? 0 }} <span style="font-size:13px;font-weight:400;color:#94a3b8;">/ {{ $active_inboxes ?? 0 }}</span>
                    </div>
                    <div style="font-size:11px;color:#94a3b8;margin-top:auto;padding-top:4px;">
                        Inboxes with randomized delay
                    </div>
                </div>
            </div>
        </a>
    </div>
</div>

<!-- Contacts stats -->
<div class="row g-3 mb-4">
    <div class="col-lg-3 col-md-6">
        <div class="card">
            <div class="card-body" style="padding:18px 20px;">
                <div style="font-size:12px;color:#64748b;font-weight:500;">Total Contacts</div>
                <div style="font-size:22px;font-weight:600;color:#0f172a;margin-top:4px;">{{ number_format($total_contacts ?? 0) }}</div>
            </div>
        </div>
    </div>
    <div class="col-lg-3 col-md-6">
        <div class="card">
            <div class="card-body" style="padding:18px 20px;">
                <div style="font-size:12px;color:#64748b;font-weight:500;">Active Contacts</div>
                <div style="font-size:22px;font-weight:600;color:#0f172a;margin-top:4px;">{{ number_format($active_contacts ?? 0) }}</div>
            </div>
        </div>
    </div>
    <div class="col-lg-3 col-md-6">
        <div class="card">
            <div class="card-body" style="padding:18px 20px;">
                <div style="font-size:12px;color:#64748b;font-weight:500;">Contact Tags</div>
                <div style="font-size:22px;font-weight:600;color:#0f172a;margin-top:4px;">{{ number_format($total_tags ?? 0) }}</div>
            </div>
        </div>
    </div>
    <div class="col-lg-3 col-md-6">
        <div class="card">
            <div class="card-body" style="padding:18px 20px;">
                <div style="font-size:12px;color:#64748b;font-weight:500;">Emails Today</div>
                <div style="font-size:22px;font-weight:600;color:#0f172a;margin-top:4px;">{{ number_format($emails_sent_today ?? 0) }}</div>
            </div>
        </div>
    </div>
</div>

<!-- Live tracker widget -->
@if(isset($active_campaigns) && $active_campaigns->count() > 0)
<div class="card mb-4" style="border-color:#16a34a;">
    <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;background:#f0fdf4;">
        <h5 class="card-title"><span class="live-dot"></span> Sending now — live</h5>
        <a href="{{ route('campaigns.index') }}" style="font-size:12px;color:#16a34a;font-weight:600;text-decoration:none;">Open tracker &rarr;</a>
    </div>
    <div class="card-body p-0" id="dashLive">
        @foreach($active_campaigns as $campaign)
        <a href="{{ route('campaigns.show', $campaign) }}" class="text-decoration-none" data-dash-campaign="{{ $campaign->id }}">
            <div class="px-3 py-2 d-flex align-items-center justify-content-between" style="border-bottom:1px solid #f1f5f9;">
                <div style="min-width:0;">
                    <div style="font-size:13px;font-weight:600;color:#0f172a;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">{{ $campaign->subject ?: '(no subject)' }}</div>
                    <div style="font-size:11px;color:#64748b;"><span data-dash-sent>{{ number_format($campaign->sent_count) }}</span> sent &middot; <span data-dash-failed>{{ number_format($campaign->failed_count) }}</span> failed &middot; <span data-dash-total>{{ number_format($campaign->total_email_address) }}</span> total</div>
                </div>
                <span class="badge bg-success" data-dash-pct>{{ $campaign->progress_percentage }}%</span>
            </div>
        </a>
        @endforeach
    </div>
</div>
@push('scripts')
<script>
$(document).ready(function(){
    function tick(){
        if(document.hidden) return;
        $('[data-dash-campaign]').each(function(){
            var el = $(this), id = el.data('dash-campaign');
            $.ajax({ url: '/campaigns/' + id + '/live', success: function(res){
                var c = res.campaign;
                el.find('[data-dash-sent]').text(Number(c.sent).toLocaleString());
                el.find('[data-dash-failed]').text(Number(c.failed).toLocaleString());
                el.find('[data-dash-total]').text(Number(c.total).toLocaleString());
                el.find('[data-dash-pct]').text(c.progress + '%');
                if(c.is_finished) setTimeout(function(){ location.reload(); }, 4000);
            }});
        });
    }
    @if(isset($active_campaigns) && $active_campaigns->count() > 0)
    setInterval(tick, 3000);
    @endif
});
</script>
@endpush
@push('styles')
<style>.live-dot{display:inline-block;width:9px;height:9px;border-radius:50%;background:#16a34a;margin-right:6px;animation:pulse 1.6s infinite;vertical-align:middle;}@keyframes pulse{0%{box-shadow:0 0 0 0 rgba(22,163,74,.5);}70%{box-shadow:0 0 0 8px rgba(22,163,74,0);}100%{box-shadow:0 0 0 0 rgba(22,163,74,0);}}</style>
@endpush
@endif

<!-- Quick actions + Recent operations -->
<div class="row g-3 mb-4">
    <div class="col-12 col-lg-8">
        <div class="card">
            <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;">
                <h5 class="card-title">Quick Actions</h5>
            </div>
            <div class="card-body">
                <div class="row g-2">
                    <div class="col-6 col-md-3">
                        <a href="{{ route('instant.campaign.create') }}" class="text-decoration-none">
                            <div class="qa-tile">
                                <div style="font-size:13px;font-weight:600;color:#0f172a;">Start Campaign</div>
                                <div style="font-size:12px;color:#94a3b8;margin-top:2px;">Bulk &amp; inbox rotation</div>
                            </div>
                        </a>
                    </div>
                    <div class="col-6 col-md-3">
                        <a href="{{ route('individual-emails.create') }}" class="text-decoration-none">
                            <div class="qa-tile">
                                <div style="font-size:13px;font-weight:600;color:#0f172a;">Individual Email</div>
                                <div style="font-size:12px;color:#94a3b8;margin-top:2px;">Personalized sends</div>
                            </div>
                        </a>
                    </div>
                    <div class="col-6 col-md-3">
                        <a href="{{ route('unibox.index') }}" class="text-decoration-none">
                            <div class="qa-tile">
                                <div style="font-size:13px;font-weight:600;color:#0f172a;">Unibox</div>
                                <div style="font-size:12px;color:#94a3b8;margin-top:2px;">Unified inbox replies</div>
                            </div>
                        </a>
                    </div>
                    <div class="col-6 col-md-3">
                        <a href="{{ route('warmup.index') }}" class="text-decoration-none">
                            <div class="qa-tile">
                                <div style="font-size:13px;font-weight:600;color:#0f172a;">Email Warmup</div>
                                <div style="font-size:12px;color:#94a3b8;margin-top:2px;">Ramp-up &amp; throttling</div>
                            </div>
                        </a>
                    </div>
                    <div class="col-6 col-md-3">
                        <a href="{{ route('email-templates.index') }}" class="text-decoration-none">
                            <div class="qa-tile">
                                <div style="font-size:13px;font-weight:600;color:#0f172a;">Templates</div>
                                <div style="font-size:12px;color:#94a3b8;margin-top:2px;">Manage templates</div>
                            </div>
                        </a>
                    </div>
                    <div class="col-6 col-md-3">
                        <a href="{{ route('email-accounts.index') }}" class="text-decoration-none">
                            <div class="qa-tile">
                                <div style="font-size:13px;font-weight:600;color:#0f172a;">Email Accounts</div>
                                <div style="font-size:12px;color:#94a3b8;margin-top:2px;">SMTP, IMAP &amp; limits</div>
                            </div>
                        </a>
                    </div>
                    <div class="col-6 col-md-3">
                        <a href="{{ route('contacts.index') }}" class="text-decoration-none">
                            <div class="qa-tile">
                                <div style="font-size:13px;font-weight:600;color:#0f172a;">Contacts</div>
                                <div style="font-size:12px;color:#94a3b8;margin-top:2px;">Manage contacts</div>
                            </div>
                        </a>
                    </div>
                    <div class="col-6 col-md-3">
                        <a href="{{ route('tags.index') }}" class="text-decoration-none">
                            <div class="qa-tile">
                                <div style="font-size:13px;font-weight:600;color:#0f172a;">Tags</div>
                                <div style="font-size:12px;color:#94a3b8;margin-top:2px;">Organize contacts</div>
                            </div>
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-4">
        <div class="card">
            <div class="card-header">
                <h5 class="card-title">Recent Campaigns</h5>
            </div>
            <div class="card-body p-0">
                @if($operations->count() > 0)
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Sent</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($operations->take(8) as $index => $operation)
                            <tr>
                                <td><span class="badge bg-dark">{{ $index + 1 }}</span></td>
                                <td><strong>{{ number_format($operation->total_email_address) }}</strong></td>
                                <td><span class="text-muted">{{ $operation->created_at->format('M d, Y') }}</span></td>
                            </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @else
                <div class="text-center py-4">
                    <p class="text-muted mb-0" style="font-size:13px;">No campaigns yet.</p>
                </div>
                @endif
            </div>
        </div>
    </div>
</div>

<!-- Recent contacts -->
@if(isset($recent_contacts) && $recent_contacts->count() > 0)
<div class="card">
    <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;">
        <h5 class="card-title">Recently Added Contacts</h5>
        <a href="{{ route('contacts.index') }}" class="btn btn-outline-primary btn-sm">View all</a>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Company</th>
                        <th>Tags</th>
                        <th>Status</th>
                        <th>Added</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($recent_contacts->take(5) as $contact)
                    <tr>
                        <td><strong>{{ $contact->name ?: 'N/A' }}</strong></td>
                        <td><span class="text-muted">{{ $contact->email }}</span></td>
                        <td><span class="text-muted">{{ $contact->company ?: '—' }}</span></td>
                        <td>
                            @foreach($contact->tags->take(2) as $tag)
                                <span class="badge bg-light text-dark me-1">{{ $tag->name }}</span>
                            @endforeach
                            @if($contact->tags->count() > 2)
                                <span class="badge bg-light text-muted">+{{ $contact->tags->count() - 2 }}</span>
                            @endif
                        </td>
                        <td>
                            <span class="badge {{ $contact->status === 'active' ? 'bg-success' : 'bg-secondary' }}">
                                {{ ucfirst($contact->status) }}
                            </span>
                        </td>
                        <td><span class="text-muted">{{ $contact->created_at->diffForHumans() }}</span></td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>
@endif

@push('styles')
<style>
.dash-stat-link {
    transition: border-color 0.18s, box-shadow 0.18s, transform 0.18s;
}
.dash-stat-link:hover {
    border-color: #0f172a;
    box-shadow: 0 4px 12px rgba(15, 23, 42, 0.07);
    transform: translateY(-2px);
}
.qa-tile {
    padding: 16px;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    transition: border-color 0.2s, box-shadow 0.2s, transform 0.2s;
}
.qa-tile:hover {
    border-color: #0f172a;
    box-shadow: 0 4px 12px rgba(15, 23, 42, 0.08);
    transform: translateY(-2px);
}
@media (max-width: 575.98px) {
    .qa-tile {
        padding: 12px;
    }
    .qa-tile div:first-child {
        font-size: 12px !important;
    }
}
</style>
@endpush

@push('scripts')
<script>
(function tick() {
    const el = document.getElementById('liveTime');
    if (el) {
        el.innerText = new Date().toLocaleTimeString('en-US', {
            hour: '2-digit', minute: '2-digit', second: '2-digit'
        });
    }
    requestAnimationFrame(() => setTimeout(tick, 1000));
})();
</script>
@endpush
@endsection
