<?php

use FluxErp\Support\Banking\Sepa;

test('isSepaIban recognizes SEPA countries', function (): void {
    expect(Sepa::isSepaIban('DE89370400440532013000'))->toBeTrue()
        ->and(Sepa::isSepaIban('de89 3704 0044 0532 0130 00'))->toBeTrue()
        ->and(Sepa::isSepaIban('CH9300762011623852957'))->toBeTrue();
});

test('isSepaIban rejects non SEPA and empty values', function (): void {
    expect(Sepa::isSepaIban('AE070331234567890123456'))->toBeFalse()
        ->and(Sepa::isSepaIban(null))->toBeFalse()
        ->and(Sepa::isSepaIban(''))->toBeFalse();
});

test('COUNTRIES is the EPC list without XK', function (): void {
    expect(Sepa::COUNTRIES)->toContain('DE', 'GB', 'CH', 'VA', 'RS', 'GI')
        ->not->toContain('XK');
});

test('clearingSystemCode maps countries', function (): void {
    expect(Sepa::clearingSystemCode('US'))->toBe('USABA')
        ->and(Sepa::clearingSystemCode('au'))->toBe('AUBSB')
        ->and(Sepa::clearingSystemCode('DE'))->toBe('DEBLZ')
        ->and(Sepa::clearingSystemCode('JP'))->toBeNull();
});
