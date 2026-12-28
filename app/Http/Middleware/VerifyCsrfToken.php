<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * The URIs that should be excluded from CSRF verification.
     *
     * @var array<int, string>
     */
    protected $except = [
        // RFC 8058 one-click unsubscribe: Gmail/Yahoo POST here without a CSRF token.
        // Signed URL signature protects against forgery.
        'unsubscribe',
        'unsubscribe/*',
        // GREEN-API inbound webhooks (verified via per-instance secret path segment).
        'webhooks/green-api/*',
    ];
}
