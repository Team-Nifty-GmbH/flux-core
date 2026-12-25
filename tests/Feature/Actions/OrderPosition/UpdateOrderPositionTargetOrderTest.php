<?php

use FluxErp\Actions\OrderPosition\UpdateOrderPosition;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Tenant;
use FluxErp\Models\VatRate;
use FluxErp\Models\Warehouse;

beforeEach(function (): void {
    Warehouse::factory()->create(['is_default' => true]);
    $contact = Contact::factory()->create();

    $this->orderAttributes = [
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true])
            ->getKey(),
        'address_invoice_id' => Address::factory()->create(['contact_id' => $contact->getKey()])->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached($this->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => false,
    ];

    $this->position = OrderPosition::factory()->create([
        'order_id' => Order::factory()->create($this->orderAttributes)->getKey(),
        'vat_rate_id' => VatRate::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
});

test('update order position moves the position to another open order', function (): void {
    $target = Order::factory()->create($this->orderAttributes);

    $updated = UpdateOrderPosition::make([
        'id' => $this->position->getKey(),
        'order_id' => $target->getKey(),
    ])->validate()->execute();

    expect($updated->order_id)->toBe($target->getKey());
});

test('update order position refuses a locked target order', function (): void {
    $target = Order::factory()->create($this->orderAttributes);
    Order::query()->whereKey($target->getKey())->update(['is_locked' => true]);

    UpdateOrderPosition::assertValidationErrors([
        'id' => $this->position->getKey(),
        'order_id' => $target->getKey(),
    ], 'is_locked');

    expect($this->position->refresh()->order_id)->not->toBe($target->getKey());
});

test('update order position refuses a target order of another tenant', function (): void {
    $target = Order::factory()->create(array_merge(
        $this->orderAttributes,
        ['tenant_id' => Tenant::factory()->create()->getKey()]
    ));

    UpdateOrderPosition::assertValidationErrors([
        'id' => $this->position->getKey(),
        'order_id' => $target->getKey(),
    ], 'order_id');

    expect($this->position->refresh()->order_id)->not->toBe($target->getKey());
});
