<?php

use FluxErp\Rules\NationalBankCode;
use Illuminate\Support\Facades\Validator;

function passesNationalBankCode(?string $country, ?string $value): bool
{
    return Validator::make(
        ['code' => $value],
        ['code' => new NationalBankCode($country)]
    )->passes();
}

test('US accepts a valid ABA routing number', function (): void {
    expect(passesNationalBankCode('US', '026009593'))->toBeTrue();
});

test('US rejects a bad ABA checksum and a wrong length', function (): void {
    expect(passesNationalBankCode('US', '026009594'))->toBeFalse()
        ->and(passesNationalBankCode('US', '12345678'))->toBeFalse();
});

test('AU normalizes the BSB and requires six digits', function (): void {
    expect(passesNationalBankCode('AU', '062-000'))->toBeTrue()
        ->and(passesNationalBankCode('AU', '06200'))->toBeFalse();
});

test('DE requires eight digits', function (): void {
    expect(passesNationalBankCode('DE', '37040044'))->toBeTrue()
        ->and(passesNationalBankCode('DE', '3704004'))->toBeFalse();
});

test('country is case insensitive', function (): void {
    expect(passesNationalBankCode('de', '37040044'))->toBeTrue();
});

test('other or missing country allows up to 35 characters', function (): void {
    expect(passesNationalBankCode('JP', '0005'))->toBeTrue()
        ->and(passesNationalBankCode(null, str_repeat('a', 35)))->toBeTrue()
        ->and(passesNationalBankCode(null, str_repeat('a', 36)))->toBeFalse();
});
