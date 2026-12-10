<?php

namespace App\Rules;

use App\Support\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class IndonesianPhone implements ValidationRule
{
    public const MESSAGE = 'Nomor WhatsApp tidak valid. Contoh yang benar: 081234567890.';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (PhoneNumber::normalize((string) $value) === null) {
            $fail(self::MESSAGE);
        }
    }
}
