<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** An address has words in it: a phone number or an email was once saved as one, and an order copied it (2026-12-30). */
class RealAddress implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $value = trim((string) $value);
        if ($value === '') return;
        if (! preg_match('/\p{L}{3}/u', $value) || preg_match('/^\S+@\S+$/', $value)) {
            $fail('That is not an address: it needs the street, the city and the postal code. (Eso no es una dirección.)');
        }
    }
}
