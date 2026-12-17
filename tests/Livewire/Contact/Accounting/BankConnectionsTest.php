<?php

use FluxErp\Livewire\Contact\Accounting\BankConnections;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use Livewire\Livewire;

test('renders successfully', function (): void {
    $contact = Contact::factory()->create();

    Livewire::test(BankConnections::class, ['contactId' => $contact->getKey()])
        ->assertOk();
});

test('edit with null resets form and opens modal', function (): void {
    $contact = Contact::factory()->create();

    Livewire::test(BankConnections::class, ['contactId' => $contact->getKey()])
        ->call('edit', null)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('contactBankConnection.id', null)
        ->assertSet('contactBankConnection.iban', null)
        ->assertSet('contactBankConnection.account_holder', null)
        ->assertOpensModal('edit-contact-bank-connection');
});

test('edit with model fills form', function (): void {
    $contact = Contact::factory()->create();
    $bankConnection = ContactBankConnection::factory()->create([
        'contact_id' => $contact->getKey(),
    ]);

    Livewire::test(BankConnections::class, ['contactId' => $contact->getKey()])
        ->call('edit', $bankConnection->getKey())
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('contactBankConnection.id', $bankConnection->getKey())
        ->assertSet('contactBankConnection.iban', $bankConnection->iban)
        ->assertOpensModal('edit-contact-bank-connection');
});

function bankConnectionsTestCountry(string $iso): Country
{
    return Country::query()->where('iso_alpha2', $iso)->first()
        ?? Country::factory()->create([
            'iso_alpha2' => $iso,
            'language_id' => Language::factory(),
            'currency_id' => Currency::factory(),
        ]);
}

test('saves a bank account without iban', function (): void {
    $contact = Contact::factory()->create();
    $us = bankConnectionsTestCountry('US');

    Livewire::test(BankConnections::class, ['contactId' => $contact->getKey()])
        ->call('edit', null)
        ->set('contactBankConnection.account_number', '1234 5678-9')
        ->set('contactBankConnection.bank_code', '026009593')
        ->set('contactBankConnection.bank_country_id', $us->getKey())
        ->set('contactBankConnection.bic', 'CHASUS33')
        ->set('contactBankConnection.account_holder', 'John Doe')
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    $connection = ContactBankConnection::query()
        ->where('contact_id', $contact->getKey())
        ->sole();

    expect($connection->account_number)->toBe('123456789')
        ->and($connection->bank_code)->toBe('026009593')
        ->and($connection->bank_country_id)->toBe($us->getKey())
        ->and($connection->iban)->toBeEmpty();
});

test('saves an iban with bank country and empty bank code', function (): void {
    $contact = Contact::factory()->create();
    $de = bankConnectionsTestCountry('DE');

    Livewire::test(BankConnections::class, ['contactId' => $contact->getKey()])
        ->call('edit', null)
        ->set('contactBankConnection.iban', 'DE89 3704 0044 0532 0130 00')
        ->set('contactBankConnection.bank_country_id', $de->getKey())
        ->set('contactBankConnection.bank_code', '')
        ->set('contactBankConnection.account_number', '')
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    $connection = ContactBankConnection::query()
        ->where('contact_id', $contact->getKey())
        ->sole();

    expect($connection->iban)->toBe('DE89370400440532013000')
        ->and($connection->bank_code)->toBeNull()
        ->and($connection->account_number)->toBeNull();
});

test('an invalid routing number shows an error on the bank code', function (): void {
    $contact = Contact::factory()->create();

    Livewire::test(BankConnections::class, ['contactId' => $contact->getKey()])
        ->call('edit', null)
        ->set('contactBankConnection.account_number', '123456789')
        ->set('contactBankConnection.bank_code', '123456789')
        ->set('contactBankConnection.bank_country_id', bankConnectionsTestCountry('US')->getKey())
        ->set('contactBankConnection.bic', 'CHASUS33')
        ->call('save')
        ->assertReturned(false)
        ->assertHasErrors('contactBankConnection.bank_code');

    expect(ContactBankConnection::query()->where('contact_id', $contact->getKey())->exists())
        ->toBeFalse();
});

test('renders the foreign bank account fields with country dependent bank code labels', function (): void {
    $contact = Contact::factory()->create();
    $us = bankConnectionsTestCountry('US');
    $au = bankConnectionsTestCountry('AU');

    Livewire::test(BankConnections::class, ['contactId' => $contact->getKey()])
        ->assertSee('contactBankConnection.account_number', false)
        ->assertSee('contactBankConnection.bank_code', false)
        ->assertSee('contactBankConnection.bank_country_id', false)
        ->assertSee(__('Account number'))
        ->assertSee(__('Bank code'))
        ->assertSee(__('Routing number'))
        ->assertSee(__('BSB'))
        // The id to iso map is rendered through @js, which escapes the quotes.
        ->assertSee('\\u0022' . $us->getKey() . '\\u0022:\\u0022US\\u0022', false)
        ->assertSee('\\u0022' . $au->getKey() . '\\u0022:\\u0022AU\\u0022', false);
});
