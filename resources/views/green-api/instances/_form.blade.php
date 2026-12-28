@if($errors->any())
    <div class="alert alert-danger alert-permanent mb-3" style="font-size:13px;">
        <ul class="mb-0 ps-3">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
@endif

<div class="row g-3">
    <div class="col-md-6">
        <label class="form-label">Instance Name <span class="text-danger">*</span></label>
        <input type="text" name="name" class="form-control" value="{{ old('name', $instance->name) }}" placeholder="e.g. Sales WhatsApp #1" required>
    </div>

    <div class="col-md-3">
        <label class="form-label">Channel <span class="text-danger">*</span></label>
        <select name="channel" class="form-select" required>
            @foreach(config('green_api.channels', ['whatsapp' => 'WhatsApp']) as $key => $label)
                <option value="{{ $key }}" {{ old('channel', $instance->channel) === $key ? 'selected' : '' }}>{{ $label }}</option>
            @endforeach
        </select>
    </div>

    <div class="col-md-3">
        <label class="form-label">Phone Number (optional)</label>
        <input type="text" name="phone_number" class="form-control" value="{{ old('phone_number', $instance->phone_number) }}" placeholder="+8801712345678">
    </div>

    <div class="col-md-6">
        <label class="form-label">API URL <span class="text-danger">*</span></label>
        <input type="url" name="api_url" class="form-control" value="{{ old('api_url', $instance->api_url) }}" placeholder="https://7103.api.greenapi.com" required>
        <div class="form-text">Copy from GREEN-API console (e.g. <code>https://api.green-api.com</code> or your instance URL).</div>
    </div>

    <div class="col-md-6">
        <label class="form-label">Media URL (optional)</label>
        <input type="url" name="media_url" class="form-control" value="{{ old('media_url', $instance->media_url) }}" placeholder="https://7103.media.greenapi.com">
        <div class="form-text">Used for uploading local attachments (<code>sendFileByUpload</code>).</div>
    </div>

    <div class="col-md-6">
        <label class="form-label">idInstance <span class="text-danger">*</span></label>
        <input type="text" name="id_instance" class="form-control" value="{{ old('id_instance', $instance->id_instance) }}" placeholder="7103123456" required>
    </div>

    <div class="col-md-6">
        <label class="form-label">apiTokenInstance @if(!$instance->exists)<span class="text-danger">*</span>@endif</label>
        <input type="password" name="api_token_instance" class="form-control" placeholder="{{ $instance->exists ? 'Leave blank to keep existing token' : 'Paste your GREEN-API token' }}" {{ $instance->exists ? '' : 'required' }}>
        <div class="form-text">Stored encrypted using Laravel <code>Crypt</code>.</div>
    </div>

    <div class="col-md-12"><hr class="my-1"></div>

    <div class="col-md-4">
        <label class="form-label">Daily Message Limit</label>
        <input type="number" name="daily_limit" class="form-control" min="0" value="{{ old('daily_limit', $instance->daily_limit) }}" placeholder="100">
        <div class="form-text"><code>0</code> = unlimited (anti-ban recommended: 50–150/day).</div>
    </div>

    <div class="col-md-4">
        <label class="form-label">Min Delay Between Sends (sec)</label>
        <input type="number" name="min_delay_seconds" class="form-control" min="0" value="{{ old('min_delay_seconds', $instance->min_delay_seconds) }}" placeholder="15">
    </div>

    <div class="col-md-4">
        <label class="form-label">Max Delay Between Sends (sec)</label>
        <input type="number" name="max_delay_seconds" class="form-control" min="0" value="{{ old('max_delay_seconds', $instance->max_delay_seconds) }}" placeholder="45">
    </div>

    <div class="col-md-12">
        <label class="form-label">Notes</label>
        <textarea name="notes" rows="2" class="form-control" placeholder="Internal note about this number / plan...">{{ old('notes', $instance->notes) }}</textarea>
    </div>

    <div class="col-md-6 d-flex align-items-center gap-4 pt-1">
        <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" name="is_active" value="1" id="instActive" {{ old('is_active', $instance->is_active) ? 'checked' : '' }}>
            <label class="form-check-label" for="instActive">Active</label>
        </div>
        <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" name="is_default" value="1" id="instDefault" {{ old('is_default', $instance->is_default) ? 'checked' : '' }}>
            <label class="form-check-label" for="instDefault">Default for channel</label>
        </div>
    </div>
</div>
