<?php

namespace FluxErp\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class NationalBankCode implements ValidationRule
{
    public function __construct(protected ?string $countryIso = null) {}

    // Account numbers and bank codes are stored and checked without separators, upper case.
    public static function normalize(string $value): string
    {
        return preg_replace('/[\s-]+/', '', strtoupper($value));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $value = static::normalize((string) $value);

        $valid = match (strtoupper((string) $this->countryIso)) {
            'US' => $this->isValidAba($value),
            'AU' => preg_match('/^\d{6}$/', $value) === 1,
            'DE' => preg_match('/^\d{8}$/', $value) === 1,
            default => strlen($value) <= 35,
        };

        if (! $valid) {
            $fail('The sent national bank code is not valid')->translate();
        }
    }

    protected function isValidAba(string $value): bool
    {
        if (preg_match('/^\d{9}$/', $value) !== 1) {
            return false;
        }

        $d = array_map('intval', str_split($value));

        return (3 * ($d[0] + $d[3] + $d[6]) + 7 * ($d[1] + $d[4] + $d[7]) + ($d[2] + $d[5] + $d[8])) % 10 === 0;
    }
}
