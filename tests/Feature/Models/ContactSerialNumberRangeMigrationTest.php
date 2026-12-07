<?php

use FluxErp\Models\Contact;
use FluxErp\Models\SerialNumberRange;

beforeEach(function (): void {
    foreach (['debtor_number' => 40611, 'creditor_number' => 80611] as $type => $currentNumber) {
        SerialNumberRange::factory()->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'model_type' => 'contact',
            'type' => $type,
            'current_number' => $currentNumber,
            'prefix' => null,
            'suffix' => null,
        ]);
    }

    $this->migration = require __DIR__
        . '/../../../database/migrations/2026_12_07_100000_migrate_debtor_and_creditor_number_serial_number_ranges.php';
});

test('a contact created after the tenant drop continues the debtor and creditor range of the tenant', function (): void {
    // Contacts have no tenant_id anymore, so this starts a second range at 1
    $contact = Contact::factory()->create();
    expect($contact->debtor_number)->toBe('1')
        ->and($contact->creditor_number)->toBe('1');

    $this->migration->up();

    $ranges = SerialNumberRange::query()
        ->where('model_type', 'contact')
        ->whereIn('type', ['debtor_number', 'creditor_number'])
        ->get();

    expect($ranges)->toHaveCount(2)
        ->and($ranges->pluck('tenant_id')->filter())->toBeEmpty();

    $contact = Contact::factory()->create();
    expect($contact->debtor_number)->toBe('40612')
        ->and($contact->creditor_number)->toBe('80612');
});

test('the migration leaves a single range without tenant untouched', function (): void {
    SerialNumberRange::query()
        ->where('model_type', 'contact')
        ->update(['tenant_id' => null]);

    $this->migration->up();

    expect(SerialNumberRange::query()->where('type', 'debtor_number')->value('current_number'))
        ->toEqual(40611);
});
