<?php

namespace FluxErp\Support\Banking;

class Sepa
{
    public const COUNTRIES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU',
        'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
        'IS', 'LI', 'NO',
        'CH', 'GB', 'GI', 'MC', 'SM', 'VA', 'AD', 'AL', 'MD', 'ME', 'MK', 'RS',
    ];

    public static function clearingSystemCode(string $countryIso): ?string
    {
        return match (strtoupper($countryIso)) {
            'US' => 'USABA',
            'AU' => 'AUBSB',
            'DE' => 'DEBLZ',
            default => null,
        };
    }

    public static function isSepaIban(?string $iban): bool
    {
        if (blank($iban)) {
            return false;
        }

        return in_array(
            substr(strtoupper(str_replace(' ', '', $iban)), 0, 2),
            static::COUNTRIES,
            true
        );
    }
}
