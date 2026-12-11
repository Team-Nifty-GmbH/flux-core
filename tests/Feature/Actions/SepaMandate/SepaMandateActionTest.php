<?php

use FluxErp\Actions\SepaMandate\CreateSepaMandate;
use FluxErp\Actions\SepaMandate\DeleteSepaMandate;
use FluxErp\Actions\SepaMandate\UpdateSepaMandate;
use FluxErp\Models\Contact;
use FluxErp\Models\SepaMandate;
use FluxErp\Models\Tenant;
use Illuminate\Validation\ValidationException;

test('create sepa mandate', function (): void {
    $contact = Contact::factory()->create();

    $mandate = CreateSepaMandate::make([
        'contact_id' => $contact->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'sepa_mandate_type_enum' => 'BASIC',
    ])->validate()->execute();

    expect($mandate)->contact_id->toBe($contact->getKey());
});

test('create sepa mandate requires contact_id tenant_id type', function (): void {
    CreateSepaMandate::assertValidationErrors([], ['contact_id', 'tenant_id', 'sepa_mandate_type_enum']);
});

test('update sepa mandate', function (): void {
    $contact = Contact::factory()->create();
    $mandate = CreateSepaMandate::make([
        'contact_id' => $contact->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'sepa_mandate_type_enum' => 'BASIC',
    ])->validate()->execute();

    $updated = UpdateSepaMandate::make([
        'id' => $mandate->getKey(),
        'signed_date' => '2026-04-01',
    ])->validate()->execute();

    expect($updated->signed_date)->not->toBeNull();
});

test('delete sepa mandate', function (): void {
    $contact = Contact::factory()->create();
    $mandate = CreateSepaMandate::make([
        'contact_id' => $contact->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'sepa_mandate_type_enum' => 'BASIC',
    ])->validate()->execute();

    expect(DeleteSepaMandate::make(['id' => $mandate->getKey()])
        ->validate()->execute())->toBeTrue();
});

test('create sepa mandate keeps a given mandate reference number', function (): void {
    $contact = Contact::factory()->create();

    $mandate = CreateSepaMandate::make([
        'contact_id' => $contact->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'sepa_mandate_type_enum' => 'BASIC',
        'mandate_reference_number' => 'MANDATE-2019-0815',
    ])->validate()->execute();

    expect($mandate->mandate_reference_number)->toBe('MANDATE-2019-0815');
});

test('create sepa mandate without mandate reference number uses the number range', function (): void {
    $contact = Contact::factory()->create();

    $mandate = CreateSepaMandate::make([
        'contact_id' => $contact->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'sepa_mandate_type_enum' => 'BASIC',
        'mandate_reference_number' => null,
    ])->validate()->execute();

    expect($mandate->mandate_reference_number)->not->toBeEmpty();
});

test('create sepa mandate refuses a mandate reference number taken in the same tenant', function (): void {
    $contact = Contact::factory()->create();
    $existing = CreateSepaMandate::make([
        'contact_id' => $contact->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'sepa_mandate_type_enum' => 'BASIC',
        'mandate_reference_number' => 'MANDATE-2019-0815',
    ])->validate()->execute();
    $existing->delete();

    expect(fn () => CreateSepaMandate::make([
        'contact_id' => $contact->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'sepa_mandate_type_enum' => 'BASIC',
        'mandate_reference_number' => 'MANDATE-2019-0815',
    ])->validate()->execute())
        ->toThrow(ValidationException::class, 'mandate reference number');

    expect(SepaMandate::withTrashed()->where('mandate_reference_number', 'MANDATE-2019-0815')->count())->toBe(1);
});

test('create sepa mandate accepts a mandate reference number taken in another tenant', function (): void {
    $otherTenant = Tenant::factory()->create();
    $contact = Contact::factory()->create();
    $contact->tenants()->attach([$this->dbTenant->getKey(), $otherTenant->getKey()]);
    CreateSepaMandate::make([
        'contact_id' => $contact->getKey(),
        'tenant_id' => $otherTenant->getKey(),
        'sepa_mandate_type_enum' => 'BASIC',
        'mandate_reference_number' => 'MANDATE-2019-0815',
    ])->validate()->execute();

    $mandate = CreateSepaMandate::make([
        'contact_id' => $contact->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'sepa_mandate_type_enum' => 'BASIC',
        'mandate_reference_number' => 'MANDATE-2019-0815',
    ])->validate()->execute();

    expect($mandate->tenant_id)->toBe($this->dbTenant->getKey())
        ->and($mandate->mandate_reference_number)->toBe('MANDATE-2019-0815');
});

test('update sepa mandate keeps the mandate reference number', function (): void {
    $contact = Contact::factory()->create();
    $mandate = CreateSepaMandate::make([
        'contact_id' => $contact->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'sepa_mandate_type_enum' => 'BASIC',
        'mandate_reference_number' => 'MANDATE-2019-0815',
    ])->validate()->execute();

    $updated = UpdateSepaMandate::make([
        'id' => $mandate->getKey(),
        'mandate_reference_number' => 'OTHER-REFERENCE',
    ])->validate()->execute();

    expect($updated->mandate_reference_number)->toBe('MANDATE-2019-0815');
});
