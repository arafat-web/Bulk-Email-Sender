@extends('layouts.app')

@section('title', 'Unibox - BulkMailer')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('home') }}">Dashboard</a></li>
    <li class="breadcrumb-item active">Unibox</li>
@endsection

@push('styles')
<style>
    /* ── Unibox Unified Workspace ── */
    .unibox-shell {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
        overflow: hidden;
    }

    .unibox-toolbar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 12px 16px;
        border-bottom: 1px solid #e2e8f0;
        background: #fbfcfe;
    }

    /* Segmented Filter Tabs */
    .unibox-tabs {
        display: inline-flex;
        align-items: center;
        gap: 3px;
        padding: 3px;
        background: #f1f5f9;
        border-radius: 10px;
        flex-wrap: wrap;
    }

    .unibox-tab {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 11px;
        border-radius: 7px;
        font-size: 12.5px;
        font-weight: 500;
        color: #475569;
        text-decoration: none;
        transition: all 0.15s ease;
        white-space: nowrap;
    }

    .unibox-tab:hover {
        color: #0f172a;
        background: rgba(255, 255, 255, 0.7);
    }

    .unibox-tab.active {
        background: #0f172a;
        color: #ffffff;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.14);
    }

    .unibox-tab-count {
        font-size: 10.5px;
        font-weight: 600;
        padding: 1px 6px;
        border-radius: 999px;
        background: rgba(15, 23, 42, 0.08);
        color: #334155;
        line-height: 1.4;
    }

    .unibox-tab.active .unibox-tab-count {
        background: rgba(255, 255, 255, 0.2);
        color: #ffffff;
    }

    /* Right Controls: Custom Inbox Dropdown + Search */
    .unibox-controls {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
        flex: 1;
        justify-content: flex-end;
        min-width: 280px;
    }

    .inbox-dropdown-btn {
        display: inline-flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        height: 36px;
        min-width: 225px;
        max-width: 270px;
        padding: 0 12px;
        background: #ffffff;
        border: 1px solid #cbd5e1;
        border-radius: 9px;
        color: #0f172a;
        font-size: 12.5px;
        font-weight: 500;
        cursor: pointer;
        transition: border-color 0.15s, box-shadow 0.15s, background 0.15s;
    }

    .inbox-dropdown-btn:hover,
    .inbox-dropdown-btn[aria-expanded="true"] {
        border-color: #0f172a;
        background: #ffffff;
        box-shadow: 0 0 0 3px rgba(15, 23, 42, 0.06);
    }

    .inbox-dropdown-btn::after {
        display: none;
    }

    .inbox-dropdown-label {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        min-width: 0;
        overflow: hidden;
    }

    .inbox-dropdown-text {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .inbox-dropdown-menu {
        width: 310px;
        padding: 8px;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        box-shadow: 0 12px 32px rgba(15, 23, 42, 0.12), 0 2px 6px rgba(15, 23, 42, 0.06);
        margin-top: 6px !important;
    }

    .inbox-dropdown-search {
        position: relative;
        margin-bottom: 6px;
    }

    .inbox-dropdown-search i {
        position: absolute;
        left: 10px;
        top: 50%;
        transform: translateY(-50%);
        color: #94a3b8;
        font-size: 12px;
        pointer-events: none;
    }

    .inbox-dropdown-search input {
        width: 100%;
        height: 32px;
        padding: 4px 10px 4px 30px;
        font-size: 12px;
        border: 1px solid #e2e8f0;
        border-radius: 7px;
        background: #f8fafc;
        color: #0f172a;
        outline: none;
    }

    .inbox-dropdown-search input:focus {
        background: #ffffff;
        border-color: #0f172a;
    }

    .inbox-dropdown-list {
        max-height: 260px;
        overflow-y: auto;
        display: flex;
        flex-direction: column;
        gap: 2px;
    }

    .inbox-dropdown-item {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 8px 10px;
        border-radius: 8px;
        text-decoration: none;
        color: #1e293b;
        font-size: 12.5px;
        transition: background 0.12s;
    }

    .inbox-dropdown-item:hover {
        background: #f1f5f9;
        color: #0f172a;
    }

    .inbox-dropdown-item.active {
        background: #0f172a;
        color: #ffffff;
    }

    .inbox-dropdown-item.active .inbox-item-sub {
        color: #cbd5e1;
    }

    .inbox-dot {
        width: 7px;
        height: 7px;
        border-radius: 50%;
        flex-shrink: 0;
    }

    .inbox-item-sub {
        font-size: 11px;
        color: #64748b;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    /* Search Pill */
    .unibox-search-wrap {
        position: relative;
        width: 220px;
        max-width: 100%;
    }

    .unibox-search-wrap .search-icon {
        position: absolute;
        left: 11px;
        top: 50%;
        transform: translateY(-50%);
        color: #94a3b8;
        font-size: 13px;
        pointer-events: none;
    }

    .unibox-search-input {
        width: 100%;
        height: 36px;
        padding: 0 30px 0 32px;
        border: 1px solid #cbd5e1;
        border-radius: 9px;
        font-size: 12.5px;
        color: #0f172a;
        background: #ffffff;
        transition: border-color 0.15s, box-shadow 0.15s;
        outline: none;
    }

    .unibox-search-input:focus {
        border-color: #0f172a;
        box-shadow: 0 0 0 3px rgba(15, 23, 42, 0.06);
    }

    .unibox-search-clear {
        position: absolute;
        right: 8px;
        top: 50%;
        transform: translateY(-50%);
        color: #94a3b8;
        text-decoration: none;
        font-size: 14px;
        line-height: 1;
    }

    .unibox-search-clear:hover { color: #0f172a; }

    /* Split Panes */
    .unibox-grid {
        display: grid;
        grid-template-columns: 370px minmax(0, 1fr);
        min-height: 580px;
    }

    @media (max-width: 1100px) {
        .unibox-grid {
            grid-template-columns: 310px minmax(0, 1fr);
        }
    }

    @media (max-width: 991.98px) {
        .unibox-grid {
            grid-template-columns: 1fr;
        }
        .unibox-list-pane {
            border-right: none !important;
            border-bottom: 1px solid #e2e8f0;
        }
    }

    .unibox-list-pane {
        border-right: 1px solid #e2e8f0;
        display: flex;
        flex-direction: column;
        background: #ffffff;
    }

    .unibox-list-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 10px 16px;
        border-bottom: 1px solid #f1f5f9;
        background: #ffffff;
    }

    .unibox-list-scroll {
        flex: 1;
        max-height: 580px;
        overflow-y: auto;
    }

    .unibox-list-item {
        display: flex;
        gap: 11px;
        padding: 13px 16px;
        border-bottom: 1px solid #f1f5f9;
        text-decoration: none;
        color: inherit;
        transition: background 0.12s;
        position: relative;
    }

    .unibox-list-item:hover { background: #f8fafc; }

    .unibox-list-item.is-selected {
        background: #f1f5f9;
    }

    .unibox-list-item.is-selected::before {
        content: '';
        position: absolute;
        left: 0;
        top: 0;
        bottom: 0;
        width: 3px;
        background: #0f172a;
    }

    .unibox-avatar {
        width: 34px;
        height: 34px;
        border-radius: 9px;
        background: #e2e8f0;
        color: #0f172a;
        font-size: 12px;
        font-weight: 700;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        margin-top: 2px;
    }

    .unibox-list-item.is-unread .unibox-avatar {
        background: #0f172a;
        color: #ffffff;
    }

    .unibox-pill {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 10.5px;
        padding: 2px 7px;
        border-radius: 6px;
        background: #f1f5f9;
        color: #475569;
        font-weight: 500;
        border: 1px solid #e2e8f0;
    }

    /* Right Thread Pane */
    .unibox-detail-pane {
        display: flex;
        flex-direction: column;
        background: #fbfcfe;
    }

    .unibox-detail-header {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: center;
        gap: 10px;
        padding: 14px 20px;
        background: #ffffff;
        border-bottom: 1px solid #e2e8f0;
    }

    .unibox-action-btn {
        width: 32px;
        height: 32px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border-radius: 8px;
        border: 1px solid #e2e8f0;
        background: #ffffff;
        color: #475569;
        transition: all 0.12s;
        padding: 0;
    }

    .unibox-action-btn:hover {
        background: #f1f5f9;
        color: #0f172a;
        border-color: #cbd5e1;
    }

    .unibox-action-btn.danger:hover {
        background: #fef2f2;
        color: #dc2626;
        border-color: #fecaca;
    }

    .unibox-thread-scroll {
        flex: 1;
        padding: 18px 20px;
        max-height: 390px;
        overflow-y: auto;
    }

    .unibox-thread-card {
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 15px 18px;
        margin-bottom: 12px;
        background: #ffffff;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
    }

    .unibox-thread-card.is-outbound {
        background: #f8fafc;
        border-left: 3px solid #0f172a;
    }

    .unibox-composer {
        padding: 14px 20px 18px;
        background: #ffffff;
        border-top: 1px solid #e2e8f0;
    }

    .unibox-composer-box {
        border: 1px solid #cbd5e1;
        border-radius: 10px;
        overflow: hidden;
        transition: border-color 0.15s, box-shadow 0.15s;
    }

    .unibox-composer-box:focus-within {
        border-color: #0f172a;
        box-shadow: 0 0 0 3px rgba(15, 23, 42, 0.06);
    }

    .unibox-composer-meta {
        padding: 8px 12px;
        background: #f8fafc;
        border-bottom: 1px solid #e2e8f0;
        font-size: 11.5px;
        color: #475569;
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 6px;
    }

    .unibox-composer textarea {
        border: none !important;
        box-shadow: none !important;
        border-radius: 0 !important;
        resize: vertical;
        padding: 12px;
        font-size: 13px;
    }

    .unibox-composer-footer {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 8px 12px;
        background: #ffffff;
        border-top: 1px solid #f1f5f9;
    }

    .unibox-empty-state {
        flex: 1;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        padding: 48px 24px;
        text-align: center;
    }

    .unibox-empty-icon {
        width: 54px;
        height: 54px;
        border-radius: 14px;
        background: #f1f5f9;
        color: #64748b;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 24px;
        margin-bottom: 14px;
    }
</style>
@endpush

@section('content')
@php
    $activeAccount = $accountId ? $accounts->firstWhere('id', $accountId) : null;
    $totalUnread = (int) $counts['unread'];
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3" style="gap:12px;">
    <div>
        <h1 style="font-size:20px;font-weight:600;margin:0;letter-spacing:-0.3px;">Unibox</h1>
        <p style="font-size:13px;color:#64748b;margin:2px 0 0;">
            Unified replies across <strong>{{ $counts['imap_accounts'] }}</strong> IMAP inbox(es) &amp; <strong>{{ $counts['green_instances'] ?? 0 }}</strong> GREEN-API instance(s) &middot; {{ $totalUnread }} unread
        </p>
    </div>
    <div class="d-flex gap-2">
        <form action="{{ route('unibox.sync') }}" method="POST" class="d-inline">
            @csrf
            @if($accountId)
                <input type="hidden" name="account_id" value="{{ $accountId }}">
            @endif
            @if($instanceId ?? null)
                <input type="hidden" name="instance_id" value="{{ $instanceId }}">
            @endif
            <button type="submit" class="btn btn-primary btn-sm">
                <i class="bi bi-arrow-repeat me-1"></i>Sync Inboxes Now
            </button>
        </form>
        <a href="{{ route('email-accounts.index') }}" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-sliders me-1"></i>Manage Inboxes
        </a>
    </div>
</div>

@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show py-2 px-3 mb-3" style="font-size:13px;">
        <i class="bi bi-check-circle me-1"></i>{{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif
@if(session('warning'))
    <div class="alert alert-warning alert-dismissible fade show py-2 px-3 mb-3" style="font-size:13px;">
        <i class="bi bi-exclamation-circle me-1"></i>{{ session('warning') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif
@if(session('error'))
    <div class="alert alert-danger alert-dismissible fade show py-2 px-3 mb-3" style="font-size:13px;">
        <i class="bi bi-exclamation-triangle me-1"></i>{{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

{{-- Channel Filter Bar (Unified Email + WhatsApp + Telegram + MAX) --}}
<div class="d-flex flex-wrap gap-2 mb-3">
    @foreach([
        'all' => ['All Channels', 'bi-collection', $channelCounts['all'] ?? 0],
        'email' => ['Email', 'bi-envelope', $channelCounts['email'] ?? 0],
        'whatsapp' => ['WhatsApp', 'bi-whatsapp', $channelCounts['whatsapp'] ?? 0],
        'telegram' => ['Telegram', 'bi-telegram', $channelCounts['telegram'] ?? 0],
        'max' => ['MAX', 'bi-chat-dots-fill', $channelCounts['max'] ?? 0],
    ] as $chKey => [$chLabel, $chIcon, $chCnt])
        @php
            $chParams = ['filter' => $filter, 'channel' => $chKey, 'search' => $search];
            if (in_array($chKey, ['all', 'email'], true) && $accountId) {
                $chParams['account_id'] = $accountId;
            }
            if ($chKey === ($channel ?? 'all') && ($instanceId ?? null)) {
                $chParams['instance_id'] = $instanceId;
            }
        @endphp
        <a href="{{ route('unibox.index', array_filter($chParams)) }}"
           class="btn btn-sm {{ ($channel ?? 'all') === $chKey ? 'btn-primary' : 'btn-outline-primary' }}">
            <i class="bi {{ $chIcon }} me-1"></i>{{ $chLabel }}
            @if($chCnt > 0)
                <span class="badge {{ ($channel ?? 'all') === $chKey ? 'bg-light text-dark' : 'bg-dark text-white' }} ms-1" style="font-size:10px;">{{ $chCnt }}</span>
            @endif
        </a>
    @endforeach
</div>

{{-- Unified Unibox Shell --}}
<div class="unibox-shell">
    {{-- Top Toolbar --}}
    <div class="unibox-toolbar">
        {{-- Segmented Filter Tabs --}}
        <div class="unibox-tabs">
            @foreach([
                'inbox' => ['Inbox', 'bi-inbox', $counts['inbox']],
                'unread' => ['Unread', 'bi-envelope', $counts['unread']],
                'starred' => ['Starred', 'bi-star', $counts['starred']],
                'sent' => ['Sent', 'bi-send', $counts['sent']],
                'archived' => ['Archived', 'bi-archive', $counts['archived']],
            ] as $key => [$label, $icon, $cnt])
                <a href="{{ route('unibox.index', array_filter(['filter' => $key, 'channel' => ($channel ?? 'all') !== 'all' ? $channel : null, 'account_id' => $accountId, 'instance_id' => $instanceId ?? null, 'search' => $search])) }}"
                   class="unibox-tab {{ $filter === $key ? 'active' : '' }}">
                    <i class="bi {{ $icon }}" style="font-size:12px;"></i>
                    <span>{{ $label }}</span>
                    @if($cnt > 0)
                        <span class="unibox-tab-count">{{ $cnt }}</span>
                    @endif
                </a>
            @endforeach
        </div>

        {{-- Right Controls: Searchable Inbox Switcher + Search --}}
        <div class="unibox-controls">
            {{-- Custom Searchable Connected Inboxes Dropdown (built for 50+ inboxes) --}}
            <div class="dropdown">
                <button class="inbox-dropdown-btn dropdown-toggle" type="button" id="inboxSwitcherBtn" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
                    <span class="inbox-dropdown-label">
                        <i class="bi bi-inboxes" style="color:#475569;font-size:13px;flex-shrink:0;"></i>
                        <span class="inbox-dropdown-text">
                            @if($activeAccount)
                                {{ $activeAccount->email }}
                            @else
                                All Connected Inboxes ({{ $accounts->count() }})
                            @endif
                        </span>
                    </span>
                    <i class="bi bi-chevron-down" style="color:#64748b;font-size:11px;flex-shrink:0;"></i>
                </button>

                <div class="dropdown-menu dropdown-menu-end inbox-dropdown-menu" aria-labelledby="inboxSwitcherBtn">
                    <div class="inbox-dropdown-search">
                        <i class="bi bi-search"></i>
                        <input type="text" id="inboxFilterInput" placeholder="Filter {{ $accounts->count() }} connected inbox(es)..." autocomplete="off">
                    </div>

                    <div class="inbox-dropdown-list" id="inboxDropdownList">
                        <a href="{{ route('unibox.index', array_filter(['filter' => $filter, 'channel' => ($channel ?? 'all') !== 'all' ? $channel : null, 'instance_id' => $instanceId ?? null, 'search' => $search])) }}"
                           class="inbox-dropdown-item {{ $accountId === null ? 'active' : '' }}"
                           data-inbox-search="all connected inboxes">
                            <div class="d-flex align-items-center gap-2 min-w-0">
                                <i class="bi bi-collection" style="font-size:13px;"></i>
                                <div class="min-w-0">
                                    <div class="fw-semibold text-truncate">All Connected Inboxes</div>
                                    <div class="inbox-item-sub">{{ $accounts->count() }} total &middot; {{ $counts['imap_accounts'] }} IMAP active</div>
                                </div>
                            </div>
                            <div class="d-flex align-items-center gap-1 flex-shrink-0">
                                @if($totalUnread > 0)
                                    <span class="badge {{ $accountId === null ? 'bg-light text-dark' : 'bg-dark text-white' }}" style="font-size:10px;padding:3px 6px;">{{ $totalUnread }}</span>
                                @endif
                                @if($accountId === null)
                                    <i class="bi bi-check2" style="font-size:14px;"></i>
                                @endif
                            </div>
                        </a>

                        @if($accounts->isNotEmpty())
                            <hr class="my-1" style="border-color:#e2e8f0;">
                        @endif

                        @foreach($accounts as $acc)
                            @php
                                $accUnread = (int) ($unreadByAccount[$acc->id] ?? 0);
                                $isCurrentAcc = (int) $accountId === (int) $acc->id;
                            @endphp
                            <a href="{{ route('unibox.index', array_filter(['filter' => $filter, 'account_id' => $acc->id, 'search' => $search])) }}"
                               class="inbox-dropdown-item {{ $isCurrentAcc ? 'active' : '' }}"
                               data-inbox-search="{{ strtolower($acc->name.' '.$acc->email) }}">
                                <div class="d-flex align-items-center gap-2 min-w-0">
                                    <span class="inbox-dot" style="background:{{ $acc->hasImapConfigured() && $acc->is_active ? '#16a34a' : '#cbd5e1' }};" title="{{ $acc->hasImapConfigured() ? 'IMAP Configured' : 'IMAP Not Set' }}"></span>
                                    <div class="min-w-0">
                                        <div class="fw-medium text-truncate">{{ $acc->email }}</div>
                                        <div class="inbox-item-sub">{{ $acc->name }}</div>
                                    </div>
                                </div>
                                <div class="d-flex align-items-center gap-1 flex-shrink-0">
                                    @if($accUnread > 0)
                                        <span class="badge {{ $isCurrentAcc ? 'bg-light text-dark' : 'bg-primary' }}" style="font-size:10px;padding:3px 6px;">{{ $accUnread }}</span>
                                    @endif
                                    @if($isCurrentAcc)
                                        <i class="bi bi-check2" style="font-size:14px;"></i>
                                    @endif
                                </div>
                            </a>
                        @endforeach
                    </div>
                </div>
            </div>

            {{-- Search Input --}}
            <form method="GET" action="{{ route('unibox.index') }}" class="unibox-search-wrap">
                <input type="hidden" name="filter" value="{{ $filter }}">
                @if(($channel ?? 'all') !== 'all')
                    <input type="hidden" name="channel" value="{{ $channel }}">
                @endif
                @if($accountId)
                    <input type="hidden" name="account_id" value="{{ $accountId }}">
                @endif
                @if($instanceId ?? null)
                    <input type="hidden" name="instance_id" value="{{ $instanceId }}">
                @endif
                <i class="bi bi-search search-icon"></i>
                <input type="text" name="search" class="unibox-search-input" value="{{ $search }}" placeholder="Search replies...">
                @if($search)
                    <a href="{{ route('unibox.index', array_filter(['filter' => $filter, 'channel' => ($channel ?? 'all') !== 'all' ? $channel : null, 'account_id' => $accountId, 'instance_id' => $instanceId ?? null])) }}" class="unibox-search-clear" title="Clear search">
                        <i class="bi bi-x-circle-fill"></i>
                    </a>
                @endif
            </form>
        </div>
    </div>

    {{-- Split-Pane Content --}}
    <div class="unibox-grid">
        {{-- Left Pane: Conversation List --}}
        <div class="unibox-list-pane">
            <div class="unibox-list-header">
                <span style="font-size:11.5px;font-weight:600;text-transform:uppercase;letter-spacing:0.06em;color:#64748b;">
                    Conversations ({{ $messages->total() }})
                </span>
                <span class="unibox-pill" style="font-size:10px;">
                    <i class="bi bi-shield-check"></i> Warmup &amp; bounces hidden
                </span>
            </div>

            @if($messages->isEmpty())
                <div class="unibox-empty-state">
                    <div class="unibox-empty-icon">
                        <i class="bi bi-inbox"></i>
                    </div>
                    <div style="font-size:14px;font-weight:600;color:#0f172a;margin-bottom:4px;">No conversations here yet</div>
                    <p style="font-size:12.5px;color:#64748b;max-width:250px;margin-bottom:14px;">
                        @if($counts['imap_accounts'] === 0)
                            Add IMAP credentials to your email accounts to pull prospect replies into Unibox automatically.
                        @else
                            New replies from your connected inboxes will appear here every 5 minutes or when you click Sync.
                        @endif
                    </p>
                    @if($counts['imap_accounts'] === 0)
                        <a href="{{ route('email-accounts.index') }}" class="btn btn-outline-primary btn-sm">
                            <i class="bi bi-envelope-plus me-1"></i>Configure IMAP on an Inbox
                        </a>
                    @endif
                </div>
            @else
                <div class="unibox-list-scroll">
                    @foreach($messages as $msg)
                        @php
                            $isSelected = $selectedMessage && $selectedMessage->id === $msg->id;
                            $displaySender = $msg->direction === 'outbound' ? $msg->to_email : ($msg->from_name ?: $msg->from_email);
                            $initials = strtoupper(mb_substr(trim($displaySender), 0, 1));
                        @endphp
                        <a href="{{ route('unibox.index', array_filter(['filter' => $filter, 'channel' => ($channel ?? 'all') !== 'all' ? $channel : null, 'account_id' => $accountId, 'instance_id' => $instanceId ?? null, 'search' => $search, 'message' => $msg->id])) }}"
                           class="unibox-list-item {{ $isSelected ? 'is-selected' : '' }} {{ $msg->is_read ? 'is-read' : 'is-unread' }}">
                            <div class="unibox-avatar">{{ $initials }}</div>
                            <div class="flex-fill min-w-0">
                                <div class="d-flex justify-content-between align-items-center gap-2">
                                    <div class="text-truncate" style="font-size:13px;font-weight:{{ $msg->is_read ? '500' : '700' }};color:#0f172a;">
                                        @if(!$msg->is_read && $msg->direction === 'inbound')
                                            <span class="d-inline-block rounded-circle me-1" style="width:7px;height:7px;background:#2563eb;vertical-align:middle;"></span>
                                        @endif
                                        {{ $msg->direction === 'outbound' ? 'To: '.$msg->to_email : $displaySender }}
                                    </div>
                                    <small style="font-size:11px;color:#94a3b8;white-space:nowrap;">
                                        @if($msg->is_starred)<i class="bi bi-star-fill text-warning me-1"></i>@endif
                                        {{ $msg->received_at ? $msg->received_at->diffForHumans(null, true, true) : '' }}
                                    </small>
                                </div>
                                <div class="text-truncate mt-1" style="font-size:12.5px;font-weight:{{ $msg->is_read ? '400' : '600' }};color:#1e293b;">
                                    {{ $msg->subject }}
                                </div>
                                @if($msg->snippet)
                                    <div class="text-truncate" style="font-size:12px;color:#64748b;">
                                        {{ $msg->snippet }}
                                    </div>
                                @endif
                                <div class="d-flex flex-wrap gap-1 mt-2">
                                    @if($msg->isGreenApiChannel())
                                        <span class="unibox-pill" style="background:{{ $msg->channel === 'whatsapp' ? '#dcfce7' : ($msg->channel === 'telegram' ? '#e0f2fe' : '#f1f5f9') }};color:{{ $msg->channel === 'whatsapp' ? '#166534' : ($msg->channel === 'telegram' ? '#075985' : '#0f172a') }};border-color:transparent;">
                                            <i class="bi {{ $msg->channel_icon }}"></i>{{ $msg->channel_label }}
                                        </span>
                                        @if($msg->greenApiInstance)
                                            <span class="unibox-pill">{{ $msg->greenApiInstance->name }}</span>
                                        @endif
                                    @elseif($msg->emailAccount)
                                        <span class="unibox-pill"><i class="bi bi-envelope"></i>{{ $msg->emailAccount->email }}</span>
                                    @endif
                                    @if($msg->direction === 'outbound' && $msg->delivery_status)
                                        <span class="unibox-pill" style="font-size:10px;">
                                            @if($msg->delivery_status === 'read')
                                                <i class="bi bi-check2-all text-primary"></i> read
                                            @elseif($msg->delivery_status === 'delivered')
                                                <i class="bi bi-check2-all text-success"></i> delivered
                                            @elseif($msg->delivery_status === 'failed')
                                                <i class="bi bi-exclamation-circle text-danger"></i> failed
                                            @else
                                                <i class="bi bi-check2"></i> sent
                                            @endif
                                        </span>
                                    @endif
                                    @if($msg->campaign)
                                        <span class="unibox-pill" style="background:#eff6ff;color:#1d4ed8;border-color:#bfdbfe;">Campaign #{{ $msg->campaign->id }}</span>
                                    @endif
                                </div>
                            </div>
                        </a>
                    @endforeach
                </div>

                @if($messages->hasPages())
                    <div class="p-2 border-top bg-white">
                        {{ $messages->links() }}
                    </div>
                @endif
            @endif
        </div>

        {{-- Right Pane: Thread & Direct Reply --}}
        <div class="unibox-detail-pane">
            @if($selectedMessage)
                <div class="unibox-detail-header">
                    <div class="min-w-0">
                        <h5 class="mb-1 text-truncate" style="font-size:15px;font-weight:600;color:#0f172a;">{{ $selectedMessage->subject }}</h5>
                        <div class="d-flex flex-wrap align-items-center gap-2" style="font-size:12px;color:#64748b;">
                            @if($selectedMessage->isGreenApiChannel())
                                <span class="unibox-pill"><i class="bi {{ $selectedMessage->channel_icon }}"></i>{{ $selectedMessage->channel_label }} &middot; {{ $selectedMessage->greenApiInstance?->name ?? 'Instance' }}</span>
                                @if($selectedMessage->chat_id)
                                    <span class="unibox-pill"><code>{{ $selectedMessage->chat_id }}</code></span>
                                @endif
                            @else
                                <span class="unibox-pill"><i class="bi bi-inboxes"></i>{{ $selectedMessage->emailAccount?->email ?? 'Unknown' }}</span>
                            @endif
                            @if($selectedMessage->contact)
                                <a href="{{ route('contacts.edit', $selectedMessage->contact) }}" class="unibox-pill text-decoration-none" style="color:#0f172a;">
                                    <i class="bi bi-person"></i>{{ $selectedMessage->contact->full_name ?: $selectedMessage->contact->email }}
                                </a>
                            @endif
                        </div>
                    </div>
                    <div class="d-flex gap-1">
                        <form action="{{ route('unibox.toggle-star', $selectedMessage) }}" method="POST">
                            @csrf
                            <button type="submit" class="unibox-action-btn" title="Star">
                                <i class="bi {{ $selectedMessage->is_starred ? 'bi-star-fill text-warning' : 'bi-star' }}"></i>
                            </button>
                        </form>
                        <form action="{{ route('unibox.toggle-read', $selectedMessage) }}" method="POST">
                            @csrf
                            <button type="submit" class="unibox-action-btn" title="{{ $selectedMessage->is_read ? 'Mark Unread' : 'Mark Read' }}">
                                <i class="bi {{ $selectedMessage->is_read ? 'bi-envelope' : 'bi-envelope-open' }}"></i>
                            </button>
                        </form>
                        <form action="{{ route('unibox.toggle-archive', $selectedMessage) }}" method="POST">
                            @csrf
                            <button type="submit" class="unibox-action-btn" title="{{ $selectedMessage->is_archived ? 'Unarchive' : 'Archive' }}">
                                <i class="bi bi-archive"></i>
                            </button>
                        </form>
                        <form action="{{ route('unibox.destroy', $selectedMessage) }}" method="POST" onsubmit="return confirm('Delete this message from Unibox?')">
                            @csrf @method('DELETE')
                            <button type="submit" class="unibox-action-btn danger" title="Delete">
                                <i class="bi bi-trash"></i>
                            </button>
                        </form>
                    </div>
                </div>

                {{-- Thread Timeline --}}
                <div class="unibox-thread-scroll">
                    @foreach($threadMessages as $item)
                        <div class="unibox-thread-card {{ $item->direction === 'outbound' ? 'is-outbound' : '' }}">
                            <div class="d-flex justify-content-between align-items-center mb-2 gap-2">
                                <div class="d-flex align-items-center gap-2 min-w-0">
                                    <div class="unibox-avatar" style="width:28px;height:28px;font-size:11px;border-radius:7px;margin-top:0;{{ $item->direction === 'outbound' ? 'background:#0f172a;color:#fff;' : '' }}">
                                        {{ strtoupper(mb_substr($item->from_name ?: $item->from_email, 0, 1)) }}
                                    </div>
                                    <div class="min-w-0">
                                        <span style="font-size:13px;font-weight:600;color:#0f172a;">{{ $item->from_name ?: $item->from_email }}</span>
                                        <span style="font-size:11.5px;color:#64748b;">&lt;{{ $item->from_email }}&gt;</span>
                                        @if($item->direction === 'outbound')
                                            <span class="badge bg-dark ms-1" style="font-size:10px;padding:2px 6px;">Your Reply</span>
                                        @endif
                                    </div>
                                </div>
                                <small style="font-size:11px;color:#94a3b8;white-space:nowrap;">
                                    {{ $item->received_at ? $item->received_at->format('M d, Y g:i A') : '' }}
                                </small>
                            </div>
                            <div style="font-size:13px;color:#1e293b;white-space:pre-wrap;word-break:break-word;line-height:1.65;">{{ $item->body_text ?: strip_tags((string) $item->body_html) }}</div>
                        </div>
                    @endforeach
                </div>

                {{-- Direct Reply Composer --}}
                <div class="unibox-composer">
                    <form action="{{ route('unibox.reply', $selectedMessage) }}" method="POST">
                        @csrf
                        <input type="hidden" name="filter" value="{{ $filter }}">
                        <input type="hidden" name="channel" value="{{ $channel ?? 'all' }}">
                        @if($accountId)
                            <input type="hidden" name="account_id" value="{{ $accountId }}">
                        @endif
                        @if($instanceId ?? null)
                            <input type="hidden" name="instance_id" value="{{ $instanceId }}">
                        @endif
                        <div class="unibox-composer-box">
                            <div class="unibox-composer-meta">
                                @if($selectedMessage->isGreenApiChannel())
                                    <i class="bi {{ $selectedMessage->channel_icon }} text-success"></i>
                                    <span>From <strong>{{ $selectedMessage->greenApiInstance?->name ?? 'GREEN-API Instance' }}</strong></span>
                                    <span style="color:#cbd5e1;">&rarr;</span>
                                    <span>To <strong>{{ $selectedMessage->direction === 'inbound' ? $selectedMessage->from_email : $selectedMessage->to_email }}</strong></span>
                                @else
                                    <i class="bi bi-reply-fill text-dark"></i>
                                    <span>From <strong>{{ $selectedMessage->emailAccount?->email }}</strong></span>
                                    <span style="color:#cbd5e1;">&rarr;</span>
                                    <span>To <strong>{{ $selectedMessage->direction === 'inbound' ? $selectedMessage->from_email : $selectedMessage->to_email }}</strong></span>
                                @endif
                            </div>
                            <textarea name="body" rows="4" class="form-control @error('body') is-invalid @enderror" placeholder="{{ $selectedMessage->isGreenApiChannel() ? 'Write your '.$selectedMessage->channel_label.' reply...' : 'Write your reply...' }}" required>{{ old('body') }}</textarea>
                            <div class="unibox-composer-footer">
                                <span style="font-size:11px;color:#94a3b8;">
                                    {{ $selectedMessage->isGreenApiChannel() ? 'Sends via GREEN-API ('.$selectedMessage->channel_label.') with quoted message threading' : 'Sends via receiving inbox SMTP with In-Reply-To threading' }}
                                </span>
                                <button type="submit" class="btn btn-primary btn-sm">
                                    <i class="bi bi-send me-1"></i>Send Reply
                                </button>
                            </div>
                        </div>
                        @error('body')<div class="text-danger mt-1" style="font-size:12px;">{{ $message }}</div>@enderror
                    </form>
                </div>
            @else
                <div class="unibox-empty-state">
                    <div class="unibox-empty-icon">
                        <i class="bi bi-chat-left-text"></i>
                    </div>
                    <div style="font-size:15px;font-weight:600;color:#0f172a;margin-bottom:4px;">Select a conversation</div>
                    <p style="font-size:13px;color:#64748b;max-width:300px;margin:0;">
                        Pick a reply from the left pane to view the full thread and respond directly from the receiving inbox.
                    </p>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const searchInput = document.getElementById('inboxFilterInput');
    const list = document.getElementById('inboxDropdownList');
    const triggerBtn = document.getElementById('inboxSwitcherBtn');

    if (triggerBtn && searchInput) {
        triggerBtn.addEventListener('shown.bs.dropdown', function () {
            searchInput.focus();
        });
    }

    if (searchInput && list) {
        searchInput.addEventListener('input', function () {
            const term = this.value.trim().toLowerCase();
            list.querySelectorAll('.inbox-dropdown-item').forEach(function (item) {
                const hay = item.getAttribute('data-inbox-search') || '';
                item.style.display = (!term || hay.includes(term)) ? '' : 'none';
            });
        });
    }
});
</script>
@endpush
