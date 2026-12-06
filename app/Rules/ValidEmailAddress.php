<?php

namespace App\Rules;

use App\Services\EmailVerifier;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidEmailAddress implements ValidationRule
{
    public function __construct(
        private bool $checkDns = true,
        private bool $checkSmtp = false
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            $fail('The :attribute field must be a valid email address.');

            return;
        }

        $result = app(EmailVerifier::class)->verify($value, $this->checkDns, $this->checkSmtp);
        if (! $result['valid']) {
            $fail($result['reason'] ? "Invalid email ({$result['reason']})." : 'The :attribute field must be a valid email address.');
        }
    }
}
