@extends('layouts.app')

@section('title', 'New Messaging Campaign - BulkMailer')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('home') }}">Dashboard</a></li>
    <li class="breadcrumb-item"><a href="{{ route('messaging-campaigns.index') }}">Messaging Campaigns</a></li>
    <li class="breadcrumb-item active">New Campaign</li>
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 style="font-size:20px;font-weight:600;margin:0;">New Messaging Campaign</h1>
        <p style="font-size:13px;color:#64748b;margin:2px 0 0;">Send personalized WhatsApp, Telegram, or MAX messages with anti-ban throttling</p>
    </div>
    <a href="{{ route('messaging-campaigns.index') }}" class="btn btn-outline-primary btn-sm">Back</a>
</div>

@if($instances->isEmpty())
    <div class="alert alert-warning alert-permanent mb-3">
        <i class="bi bi-exclamation-triangle me-2"></i>
        No active GREEN-API instance found.
        <a href="{{ route('green-api-instances.create') }}" class="fw-semibold text-dark">Add an instance first →</a>
    </div>
@endif

@if($errors->any())
    <div class="alert alert-danger alert-permanent mb-3" style="font-size:13px;">
        <ul class="mb-0 ps-3">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
@endif

<form action="{{ route('messaging-campaigns.store') }}" method="POST" enctype="multipart/form-data">
    @csrf
    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card mb-3">
                <div class="card-header"><h5 class="card-title">Campaign &amp; Message</h5></div>
                <div class="card-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label">Campaign Name <span class="text-danger">*</span></label>
                            <input type="text" name="name" class="form-control" value="{{ old('name') }}" placeholder="e.g. January Promo Follow-up" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Channel</label>
                            <select name="channel" id="channelSelect" class="form-select">
                                @foreach(config('green_api.channels', []) as $key => $label)
                                    <option value="{{ $key }}" {{ old('channel', 'whatsapp') === $key ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Instance</label>
                            <select name="green_api_instance_id" class="form-select">
                                <option value="">Default active</option>
                                @foreach($instances as $inst)
                                    <option value="{{ $inst->id }}" {{ old('green_api_instance_id') == $inst->id ? 'selected' : '' }}>
                                        {{ $inst->name }} ({{ $inst->channel_label }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="mb-2 d-flex justify-content-between align-items-center">
                        <label class="form-label mb-0">Message Body</label>
                        @if($keywords->isNotEmpty())
                            <div class="d-flex flex-wrap gap-1">
                                @foreach($keywords->take(8) as $kw)
                                    <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" style="font-size:11px;" onclick="insertKeyword('[{{ $kw->key }}]')">[{{ $kw->key }}]</button>
                                @endforeach
                            </div>
                        @endif
                    </div>
                    <textarea name="message_body" id="messageBody" rows="6" class="form-control" placeholder="Hi [first_name], thanks for connecting with us!">{{ old('message_body') }}</textarea>
                    <div class="form-text">Supports dynamic placeholders like <code>[first_name]</code>, <code>[full_name]</code>, <code>[company]</code> (same Keyword Config as emails).</div>

                    <hr class="my-3">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Upload Media / Document (optional)</label>
                            <input type="file" name="media_file" class="form-control form-control-sm" accept="image/*,video/*,audio/*,.pdf,.doc,.docx,.xls,.xlsx,.csv,.txt">
                            <div class="form-text">Max 20 MB. Sent as caption with your message body.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Or Media URL (optional)</label>
                            <input type="url" name="media_url" class="form-control form-control-sm" value="{{ old('media_url') }}" placeholder="https://example.com/flyer.jpg">
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card mb-3">
                <div class="card-header"><h5 class="card-title">Audience</h5></div>
                <div class="card-body">
                    <div class="mb-3">
                        <div class="form-check mb-1">
                            <input class="form-check-input" type="radio" name="audience_type" id="audTags" value="tags" {{ old('audience_type', 'tags') === 'tags' ? 'checked' : '' }}>
                            <label class="form-check-label" for="audTags">By Contact Tag</label>
                        </div>
                        <div class="form-check mb-1">
                            <input class="form-check-input" type="radio" name="audience_type" id="audAll" value="all_contacts" {{ old('audience_type') === 'all_contacts' ? 'checked' : '' }}>
                            <label class="form-check-label" for="audAll">All Contacts with Phone ({{ number_format($contactsWithPhoneCount) }})</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="audience_type" id="audManual" value="manual" {{ old('audience_type') === 'manual' ? 'checked' : '' }}>
                            <label class="form-check-label" for="audManual">Paste Phone Numbers</label>
                        </div>
                    </div>

                    <div id="tagsBox" class="mb-3">
                        <label class="form-label">Select Tags</label>
                        <select name="tag_ids[]" class="form-select" multiple size="5">
                            <option value="untagged">Untagged ({{ number_format($untaggedWithPhoneCount) }} w/ phone)</option>
                            @foreach($tags as $tag)
                                <option value="{{ $tag->id }}">{{ $tag->name }} ({{ $tag->contacts_count }} w/ phone)</option>
                            @endforeach
                        </select>
                    </div>

                    <div id="manualBox" class="mb-3 d-none">
                        <label class="form-label">Phone Numbers (one per line)</label>
                        <textarea name="manual_numbers" rows="5" class="form-control form-control-sm font-monospace" placeholder="+8801712345678|Rahim&#10;+8801812345678|Karim">{{ old('manual_numbers') }}</textarea>
                        <div class="form-text">Optional <code>phone|Name</code> format for personalization.</div>
                    </div>

                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" name="only_verified" value="1" id="onlyVerified" {{ old('only_verified') ? 'checked' : '' }}>
                        <label class="form-check-label" for="onlyVerified" style="font-size:12.5px;">Only WhatsApp-verified ({{ number_format($verifiedWhatsappCount) }})</label>
                    </div>
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" name="rotate_instances" value="1" id="rotateInstances" {{ old('rotate_instances') ? 'checked' : '' }}>
                        <label class="form-check-label" for="rotateInstances" style="font-size:12.5px;">Rotate across active instances</label>
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" name="use_keywords" value="1" id="useKeywords" {{ old('use_keywords', true) ? 'checked' : '' }}>
                        <label class="form-check-label" for="useKeywords" style="font-size:12.5px;">Replace <code>[keywords]</code></label>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Schedule (optional)</label>
                        <input type="datetime-local" name="scheduled_at" class="form-control form-control-sm" value="{{ old('scheduled_at') }}">
                        <div class="form-text">Leave blank to queue immediately with randomized delay.</div>
                    </div>

                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-send me-1"></i>Launch Campaign
                    </button>
                </div>
            </div>
        </div>
    </div>
</form>
@endsection

@push('scripts')
<script>
function insertKeyword(token) {
    const el = document.getElementById('messageBody');
    const start = el.selectionStart || el.value.length;
    const end = el.selectionEnd || el.value.length;
    el.value = el.value.substring(0, start) + token + el.value.substring(end);
    el.focus();
    el.setSelectionRange(start + token.length, start + token.length);
}

function toggleAudience() {
    const val = document.querySelector('input[name="audience_type"]:checked')?.value;
    document.getElementById('tagsBox').classList.toggle('d-none', val !== 'tags');
    document.getElementById('manualBox').classList.toggle('d-none', val !== 'manual');
}

document.querySelectorAll('input[name="audience_type"]').forEach(r => r.addEventListener('change', toggleAudience));
toggleAudience();
</script>
@endpush
