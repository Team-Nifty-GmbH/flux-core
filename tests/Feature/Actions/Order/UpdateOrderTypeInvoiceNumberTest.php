<?php

use FluxErp\Actions\Order\UpdateOrder;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Warehouse;

beforeEach(function (): void {
    Warehouse::factory()->create(['is_default' => true]);
    $contact = Contact::factory()->create();

    $this->orderAttributes = [
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Offer, 'is_active' => true])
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
        'invoice_number' => null,
    ];

    $this->newOrderType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Order,
        'is_active' => true,
    ]);
});

test('update order changes the order type while other orders have no invoice number', function (): void {
    Order::factory()->create($this->orderAttributes);
    $order = Order::factory()->create($this->orderAttributes);

    $updated = UpdateOrder::make([
        'id' => $order->getKey(),
        'order_type_id' => $this->newOrderType->getKey(),
    ])->validate()->execute();

    expect($updated->order_type_id)->toBe($this->newOrderType->getKey());
});

test('update order refuses an order type change when the invoice number is taken', function (): void {
    Order::factory()->create(array_merge($this->orderAttributes, ['invoice_number' => 'INV-1000']));
    $order = Order::factory()->create($this->orderAttributes);
    Order::query()->whereKey($order->getKey())->update(['invoice_number' => 'INV-1000']);

    UpdateOrder::assertValidationErrors([
        'id' => $order->getKey(),
        'order_type_id' => $this->newOrderType->getKey(),
    ], 'invoice_number');
});
