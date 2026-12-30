<?php

use FluxErp\Actions\Order\UpdateOrder;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Tenant;

beforeEach(function (): void {
    $this->contact = Contact::factory()->create();
    $this->contact->tenants()->sync([$this->dbTenant->getKey()]);
    $this->address = Address::factory()->create(['contact_id' => $this->contact->getKey()]);
    $this->bankConnection = ContactBankConnection::factory()->create([
        'contact_id' => $this->contact->getKey(),
        'bic' => 'COBADEFFXXX',
    ]);

    $this->paymentTypes = PaymentType::factory()
        ->count(2)
        ->hasAttached($this->dbTenant, relationship: 'tenants')
        ->create();
    $this->priceLists = PriceList::factory()->count(2)->create();

    $this->orderAttributes = [
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true])
            ->getKey(),
        'address_invoice_id' => $this->address->getKey(),
        'contact_id' => $this->contact->getKey(),
        'contact_bank_connection_id' => $this->bankConnection->getKey(),
        'payment_type_id' => $this->paymentTypes->first()->getKey(),
        'price_list_id' => $this->priceLists->first()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => false,
    ];
    $this->order = Order::factory()->create($this->orderAttributes);

    $this->newContact = Contact::factory()->create([
        'payment_type_id' => $this->paymentTypes->last()->getKey(),
        'price_list_id' => $this->priceLists->last()->getKey(),
    ]);
    $this->newContact->tenants()->sync([$this->dbTenant->getKey()]);
});

test('update order saves the contact the invoice address already belongs to', function (): void {
    $this->address->update(['contact_id' => $this->newContact->getKey()]);

    $updated = UpdateOrder::make([
        'id' => $this->order->getKey(),
        'contact_id' => $this->newContact->getKey(),
    ])
        ->validate()
        ->execute();

    expect($updated)
        ->contact_id->toBe($this->newContact->getKey())
        ->address_invoice_id->toBe($this->address->getKey())
        ->payment_type_id->toBe($this->paymentTypes->first()->getKey())
        ->price_list_id->toBe($this->priceLists->first()->getKey());
});

test('update order drops the bank details of the former contact', function (array $data): void {
    $this->address->update(['contact_id' => $this->newContact->getKey()]);

    expect($this->order->iban)->toBe($this->bankConnection->iban);

    $updated = UpdateOrder::make(array_merge(
        [
            'id' => $this->order->getKey(),
            'contact_id' => $this->newContact->getKey(),
        ],
        array_map(fn (string $column) => $this->order->{$column}, $data)
    ))
        ->validate()
        ->execute();

    expect($updated)
        ->contact_id->toBe($this->newContact->getKey())
        ->contact_bank_connection_id->toBeNull()
        ->iban->toBeNull()
        ->account_holder->toBeNull()
        ->bank_name->toBeNull()
        ->bic->toBeNull();
})->with([
    'contact only' => [[]],
    'with the loaded bank details' => [[
        'iban' => 'iban',
        'account_holder' => 'account_holder',
        'bank_name' => 'bank_name',
        'bic' => 'bic',
    ]],
]);

test('update order keeps only the bank details sent with the new contact', function (array $data): void {
    $this->address->update(['contact_id' => $this->newContact->getKey()]);

    $updated = UpdateOrder::make(array_merge(
        [
            'id' => $this->order->getKey(),
            'contact_id' => $this->newContact->getKey(),
        ],
        $data
    ))
        ->validate()
        ->execute();

    expect($updated->only(['contact_bank_connection_id', 'iban', 'account_holder', 'bank_name', 'bic']))
        ->toBe(array_merge(
            [
                'contact_bank_connection_id' => null,
                'iban' => null,
                'account_holder' => null,
                'bank_name' => null,
                'bic' => null,
            ],
            $data
        ));
})->with([
    'iban' => [['iban' => 'DE02120300000000202051']],
    'account holder' => [['account_holder' => 'New Account Holder']],
]);

test('update order saves a contact and its invoice address together', function (): void {
    $newAddress = Address::factory()->create(['contact_id' => $this->newContact->getKey()]);

    $updated = UpdateOrder::make([
        'id' => $this->order->getKey(),
        'address_invoice_id' => $newAddress->getKey(),
        'contact_id' => $this->newContact->getKey(),
    ])
        ->validate()
        ->execute();

    expect($updated)
        ->contact_id->toBe($this->newContact->getKey())
        ->address_invoice_id->toBe($newAddress->getKey());
});

test('update order takes the bank connection sent with the new contact', function (): void {
    $this->address->update(['contact_id' => $this->newContact->getKey()]);
    $newBankConnection = ContactBankConnection::factory()->create(['contact_id' => $this->newContact->getKey()]);

    $updated = UpdateOrder::make([
        'id' => $this->order->getKey(),
        'contact_id' => $this->newContact->getKey(),
        'contact_bank_connection_id' => $newBankConnection->getKey(),
    ])
        ->validate()
        ->execute();

    expect($updated)
        ->contact_id->toBe($this->newContact->getKey())
        ->contact_bank_connection_id->toBe($newBankConnection->getKey())
        ->iban->toBe($newBankConnection->iban);
});

test('update order keeps a bank connection that already belongs to the new contact', function (): void {
    $this->address->update(['contact_id' => $this->newContact->getKey()]);
    $this->bankConnection->update(['contact_id' => $this->newContact->getKey()]);

    $updated = UpdateOrder::make([
        'id' => $this->order->getKey(),
        'contact_id' => $this->newContact->getKey(),
    ])
        ->validate()
        ->execute();

    expect($updated)
        ->contact_bank_connection_id->toBe($this->bankConnection->getKey())
        ->iban->toBe($this->bankConnection->iban);
});

test('update order rejects a contact the invoice address does not belong to', function (): void {
    UpdateOrder::assertValidationErrors([
        'id' => $this->order->getKey(),
        'contact_id' => $this->newContact->getKey(),
    ], 'contact_id');

    $newAddress = Address::factory()->create(['contact_id' => $this->newContact->getKey()]);
    $thirdContact = Contact::factory()->create();
    $thirdContact->tenants()->sync([$this->dbTenant->getKey()]);

    UpdateOrder::assertValidationErrors([
        'id' => $this->order->getKey(),
        'address_invoice_id' => $newAddress->getKey(),
        'contact_id' => $thirdContact->getKey(),
    ], 'contact_id');
});

test('update order rejects a contact of another tenant', function (): void {
    $this->address->update(['contact_id' => $this->newContact->getKey()]);
    $this->newContact->tenants()->sync([Tenant::factory()->create()->getKey()]);

    UpdateOrder::assertValidationErrors([
        'id' => $this->order->getKey(),
        'contact_id' => $this->newContact->getKey(),
    ], 'contact_id');
});

test('update order keeps an unchanged contact that differs from the invoice address', function (): void {
    $this->address->update(['contact_id' => $this->newContact->getKey()]);

    $updated = UpdateOrder::make([
        'id' => $this->order->getKey(),
        'contact_id' => $this->contact->getKey(),
        'header' => 'Changed header',
    ])
        ->validate()
        ->execute();

    expect($updated)
        ->contact_id->toBe($this->contact->getKey())
        ->contact_bank_connection_id->toBe($this->bankConnection->getKey())
        ->header->toBe('Changed header');
});

test('update order ignores an empty contact', function (): void {
    $updated = UpdateOrder::make([
        'id' => $this->order->getKey(),
        'contact_id' => null,
    ])
        ->validate()
        ->execute();

    expect($updated->contact_id)->toBe($this->contact->getKey());
});

test('update order still follows the invoice address when the contact stays the same', function (): void {
    $newAddress = Address::factory()->create(['contact_id' => $this->newContact->getKey()]);

    $updated = UpdateOrder::make([
        'id' => $this->order->getKey(),
        'address_invoice_id' => $newAddress->getKey(),
        'contact_id' => $this->contact->getKey(),
    ])
        ->validate()
        ->execute();

    expect($updated)
        ->contact_id->toBe($this->newContact->getKey())
        ->price_list_id->toBe($this->priceLists->last()->getKey());
});

test('update purchase order checks the invoice number against the new contact', function (): void {
    $purchase = OrderType::factory()
        ->create(['order_type_enum' => OrderTypeEnum::Purchase, 'is_active' => true])
        ->getKey();
    $this->order->update(['order_type_id' => $purchase, 'invoice_number' => 'INV-1']);
    $newAddress = Address::factory()->create(['contact_id' => $this->newContact->getKey()]);
    Order::factory()->create(array_merge($this->orderAttributes, [
        'order_type_id' => $purchase,
        'address_invoice_id' => $newAddress->getKey(),
        'contact_id' => $this->newContact->getKey(),
        'contact_bank_connection_id' => null,
        'invoice_number' => 'INV-1',
    ]));
    $this->address->update(['contact_id' => $this->newContact->getKey()]);

    UpdateOrder::assertValidationErrors([
        'id' => $this->order->getKey(),
        'contact_id' => $this->newContact->getKey(),
    ], 'invoice_number');
});
