<?php

use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;

beforeEach(function (): void {
    $this->contact = Contact::factory()->create();
    $this->address = Address::factory()->create(['contact_id' => $this->contact->getKey()]);
    $this->orderType = OrderType::factory()->create();
    $this->eur = Currency::query()->where('iso', 'EUR')->first()
        ?? Currency::factory()->create(['iso' => 'EUR']);

    $this->makeOrder = fn (array $attributes = []) => Order::factory()->create(array_merge([
        'tenant_id' => $this->dbTenant->getKey(),
        'contact_id' => $this->contact->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'address_delivery_id' => $this->address->getKey(),
        'order_type_id' => $this->orderType->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'currency_id' => $this->eur->getKey(),
        'iban' => null,
        'contact_bank_connection_id' => null,
    ], $attributes));
});

test('usd order with iban is foreign', function (): void {
    $usd = Currency::factory()->create(['iso' => 'USD']);

    $order = ($this->makeOrder)([
        'currency_id' => $usd->getKey(),
        'iban' => 'DE89370400440532013000',
    ]);

    expect($order->requiresForeignTransfer())->toBeTrue();
});

test('eur order with DE iban is sepa', function (): void {
    $order = ($this->makeOrder)(['iban' => 'DE89370400440532013000']);

    expect($order->requiresForeignTransfer())->toBeFalse();
});

test('eur order with AE iban is foreign', function (): void {
    $order = ($this->makeOrder)(['iban' => 'AE070331234567890123456']);

    expect($order->requiresForeignTransfer())->toBeTrue();
});

test('order without currency uses the default currency', function (): void {
    $order = ($this->makeOrder)(['iban' => 'DE89370400440532013000']);
    $order->currency_id = null;
    $order->unsetRelation('currency');

    // the test default currency is XXX
    expect(Currency::default()->iso)->not->toBe('EUR')
        ->and($order->requiresForeignTransfer())->toBeTrue();
});

test('order without iban but contact connection with account number is foreign and payeeBankDetails returns contact data', function (): void {
    $us = Country::query()->where('iso_alpha2', 'US')->first()
        ?? Country::factory()->create([
            'iso_alpha2' => 'US',
            'language_id' => $this->defaultLanguage->getKey(),
            'currency_id' => $this->eur->getKey(),
        ]);

    $connection = ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'iban' => null,
        'account_number' => '123456789',
        'bank_code' => '021000021',
        'bank_country_id' => $us->getKey(),
        'bic' => 'CHASUS33',
        'account_holder' => 'Jane Doe',
        'bank_name' => 'Chase',
    ]);

    $order = ($this->makeOrder)(['contact_bank_connection_id' => $connection->getKey()]);

    expect($order->requiresForeignTransfer())->toBeTrue()
        ->and($order->payeeBankDetails())->toBe([
            'iban' => null,
            'bic' => 'CHASUS33',
            'account_number' => '123456789',
            'bank_code' => '021000021',
            'bank_country_iso' => 'US',
            'account_holder' => 'Jane Doe',
            'bank_name' => 'Chase',
        ]);
});

test('payeeBankDetails prefers the order fields when the order has an account number', function (): void {
    $connection = ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'iban' => 'AT611904300234573201',
        'bic' => 'BKAUATWWXXX',
    ]);

    $order = ($this->makeOrder)(['contact_bank_connection_id' => $connection->getKey()]);
    $order->update(['account_number' => '987654321', 'bank_code' => '021000021']);
    $order->refresh();

    // An own account number that differs from the connection unlinks it, like a differing IBAN
    expect($order->contact_bank_connection_id)->toBeNull()
        ->and($order->payeeBankDetails())->toMatchArray([
            'iban' => null,
            'bic' => null,
            'account_number' => '987654321',
            'bank_code' => '021000021',
        ]);
});

test('switching the contact bank connection copies all account data of the new connection', function (): void {
    $us = Country::query()->where('iso_alpha2', 'US')->first()
        ?? Country::factory()->create([
            'iso_alpha2' => 'US',
            'language_id' => $this->defaultLanguage->getKey(),
            'currency_id' => $this->eur->getKey(),
        ]);
    $accountConnection = ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'iban' => null,
        'account_number' => '123456789',
        'bank_code' => '021000021',
        'bank_country_id' => $us->getKey(),
        'bic' => 'CHASUS33',
        'account_holder' => 'Jane Doe',
        'bank_name' => 'Chase',
    ]);
    $ibanConnection = ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'iban' => 'AT611904300234573201',
        'account_number' => null,
        'bank_code' => null,
        'bank_country_id' => null,
        'bic' => 'BKAUATWWXXX',
        'account_holder' => 'Max Muster',
        'bank_name' => 'Bank Austria',
    ]);

    $order = ($this->makeOrder)();
    $order->update(['contact_bank_connection_id' => $accountConnection->getKey()]);
    expect($order->refresh())
        ->account_number->toBe('123456789')
        ->bank_code->toBe('021000021')
        ->bank_country_id->toBe($us->getKey());

    $order->update(['contact_bank_connection_id' => $ibanConnection->getKey()]);

    expect($order->refresh())
        ->contact_bank_connection_id->toBe($ibanConnection->getKey())
        ->iban->toBe('AT611904300234573201')
        ->account_number->toBeNull()
        ->bank_code->toBeNull()
        ->bank_country_id->toBeNull()
        ->bic->toBe('BKAUATWWXXX')
        ->account_holder->toBe('Max Muster')
        ->bank_name->toBe('Bank Austria');
});

test('a connection id pointing to a deleted connection does not crash saving', function (): void {
    $connection = ContactBankConnection::factory()->create(['contact_id' => $this->contact->getKey()]);
    $order = ($this->makeOrder)();
    $connection->delete();

    $order->update(['contact_bank_connection_id' => $connection->getKey()]);

    expect($order->refresh()->iban)->toBeNull();
});
