<?php

use FluxErp\Actions\ContactBankConnection\CreateContactBankConnection;
use FluxErp\Actions\ContactBankConnection\DeleteContactBankConnection;
use FluxErp\Actions\ContactBankConnection\UpdateContactBankConnection;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;

beforeEach(function (): void {
    $this->contact = Contact::factory()->create();
    $this->us = Country::query()->where('iso_alpha2', 'US')->first()
        ?? Country::factory()->create([
            'iso_alpha2' => 'US',
            'language_id' => Language::factory(),
            'currency_id' => Currency::factory(),
        ]);
    $this->usAccount = [
        'contact_id' => $this->contact->getKey(),
        'account_number' => '123456789',
        'bank_code' => '026009593',
        'bank_country_id' => $this->us->getKey(),
        'bic' => 'CHASUS33',
    ];
});

test('create contact bank connection with iban', function (): void {
    $conn = CreateContactBankConnection::make([
        'contact_id' => $this->contact->getKey(),
        'iban' => 'DE89370400440532013000',
    ])->validate()->execute();

    expect($conn)->toBeInstanceOf(ContactBankConnection::class)
        ->iban->toBe('DE89370400440532013000');
});

test('update contact bank connection', function (): void {
    $conn = ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->getKey(),
    ]);

    $updated = UpdateContactBankConnection::make([
        'id' => $conn->getKey(),
        'account_holder' => 'John Doe',
    ])->validate()->execute();

    expect($updated->account_holder)->toBe('John Doe');
});

test('delete contact bank connection', function (): void {
    $conn = ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->getKey(),
    ]);

    expect(DeleteContactBankConnection::make(['id' => $conn->getKey()])
        ->validate()->execute())->toBeTrue();
});

test('create contact bank connection with account number instead of iban', function (): void {
    $conn = CreateContactBankConnection::make($this->usAccount)->validate()->execute();

    expect($conn)
        ->iban->toBeNull()
        ->account_number->toBe('123456789')
        ->bank_code->toBe('026009593')
        ->bank_country_id->toBe($this->us->getKey())
        ->and($conn->bankCountry->getKey())->toBe($this->us->getKey());
});

test('account number requires bic', function (): void {
    CreateContactBankConnection::assertValidationErrors(
        array_merge($this->usAccount, ['bic' => null]),
        'bic'
    );
});

test('account number requires bank code', function (): void {
    CreateContactBankConnection::assertValidationErrors(
        array_merge($this->usAccount, ['bank_code' => null]),
        'bank_code'
    );
});

test('bank code is validated against the bank country', function (): void {
    CreateContactBankConnection::assertValidationErrors(
        array_merge($this->usAccount, ['bank_code' => '026009594']),
        'bank_code'
    );
});

test('iban or account number is required', function (): void {
    CreateContactBankConnection::assertValidationErrors(
        ['contact_id' => $this->contact->getKey()],
        'iban'
    );
});

test('account number and bank code are normalized', function (): void {
    $conn = CreateContactBankConnection::make(
        array_merge($this->usAccount, ['account_number' => "12 34-56\n", 'bank_code' => ' 0260-09593 '])
    )->validate()->execute();

    expect($conn)
        ->account_number->toBe('123456')
        ->bank_code->toBe('026009593');
});

test('model normalizes dirty account number and bank code on save', function (): void {
    $conn = ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'account_number' => 'ab 12-3',
        'bank_code' => 'x-1 2',
    ]);

    expect($conn->refresh())
        ->account_number->toBe('AB123')
        ->bank_code->toBe('X12');
});

test('update iban connection with account fields', function (): void {
    $conn = ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->getKey(),
    ]);

    $updated = UpdateContactBankConnection::make(
        array_merge($this->usAccount, ['id' => $conn->getKey()])
    )->validate()->execute();

    expect($updated)
        ->iban->toBe($conn->iban)
        ->account_number->toBe('123456789')
        ->bank_country_id->toBe($this->us->getKey());
});

test('update validates bank code against the stored bank country', function (): void {
    $conn = CreateContactBankConnection::make($this->usAccount)->validate()->execute();

    UpdateContactBankConnection::assertValidationErrors(
        ['id' => $conn->getKey(), 'bank_code' => '026009594'],
        'bank_code'
    );
});

test('update cannot remove iban without account number', function (): void {
    $conn = ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->getKey(),
    ]);

    UpdateContactBankConnection::assertValidationErrors(
        ['id' => $conn->getKey(), 'iban' => null],
        'iban'
    );
});

test('update of account number connection keeps passing without iban', function (): void {
    $conn = CreateContactBankConnection::make($this->usAccount)->validate()->execute();

    $updated = UpdateContactBankConnection::make([
        'id' => $conn->getKey(),
        'account_holder' => 'Jane Doe',
    ])->validate()->execute();

    expect($updated->account_holder)->toBe('Jane Doe');
});

test('update requires bic when an account number is added', function (): void {
    $conn = ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'bic' => null,
    ]);

    UpdateContactBankConnection::assertValidationErrors(
        array_merge($this->usAccount, ['id' => $conn->getKey(), 'bic' => null]),
        'bic'
    );
});

test('create credit account without iban', function (): void {
    $conn = CreateContactBankConnection::make([
        'contact_id' => $this->contact->getKey(),
        'is_credit_account' => true,
        'bank_name' => 'X',
    ])->validate()->execute();

    expect($conn)
        ->is_credit_account->toBeTrue()
        ->iban->toBeNull();
});

test('an iban connection with a bank country but no bank code is accepted', function (): void {
    $de = Country::query()->where('iso_alpha2', 'DE')->first()
        ?? Country::factory()->create([
            'iso_alpha2' => 'DE',
            'language_id' => Language::factory(),
            'currency_id' => Currency::factory(),
        ]);

    $conn = CreateContactBankConnection::make([
        'contact_id' => $this->contact->getKey(),
        'iban' => 'DE89370400440532013000',
        'bank_country_id' => $de->getKey(),
        'bank_code' => null,
    ])->validate()->execute();

    expect($conn->iban)->toBe('DE89370400440532013000')
        ->and($conn->bank_code)->toBeNull();
});
