@extends('layouts.app')

@section('title', 'Edit Instance - BulkMailer')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('home') }}">Dashboard</a></li>
    <li class="breadcrumb-item"><a href="{{ route('green-api-instances.index') }}">Channel Instances</a></li>
    <li class="breadcrumb-item"><a href="{{ route('green-api-instances.show', $instance) }}">{{ $instance->name }}</a></li>
    <li class="breadcrumb-item active">Edit</li>
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 style="font-size:20px;font-weight:600;margin:0;">Edit {{ $instance->name }}</h1>
        <p style="font-size:13px;color:#64748b;margin:2px 0 0;">Update credentials, webhook target, or anti-ban throttling limits</p>
    </div>
    <a href="{{ route('green-api-instances.show', $instance) }}" class="btn btn-outline-primary btn-sm">Back</a>
</div>

<div class="card">
    <form action="{{ route('green-api-instances.update', $instance) }}" method="POST">
        @csrf @method('PUT')
        <div class="card-body">
            @include('green-api.instances._form')
        </div>
        <div class="card-footer bg-transparent d-flex justify-content-end gap-2">
            <a href="{{ route('green-api-instances.show', $instance) }}" class="btn btn-outline-primary btn-sm">Cancel</a>
            <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-check-lg me-1"></i>Update Instance</button>
        </div>
    </form>
</div>
@endsection
