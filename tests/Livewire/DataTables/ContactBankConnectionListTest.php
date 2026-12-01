<?php

use FluxErp\Livewire\DataTables\ContactBankConnectionList;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(ContactBankConnectionList::class)
        ->assertOk();
});

test('rows contain the bank country name', function (): void {
    $country = Country::factory()->create([
        'language_id' => $this->defaultLanguage->getKey(),
        'currency_id' => Currency::default()->getKey(),
    ]);
    ContactBankConnection::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'iban' => null,
        'account_number' => '123456789',
        'bank_country_id' => $country->getKey(),
    ]);

    $rows = Livewire::test(ContactBankConnectionList::class)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting()['data'];

    expect($rows[0]['bank_country.name'] ?? null)->toBe($country->name);
});
