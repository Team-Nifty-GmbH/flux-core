<?php

use FluxErp\Actions\Discount\CreateDiscount;
use FluxErp\Actions\OrderPosition\CreateOrderPosition;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\VatRate;
use FluxErp\Models\Warehouse;

beforeEach(function (): void {
    $contact = Contact::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create();
    $address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $this->vatRate = VatRate::factory()->create(['rate_percentage' => 0.19]);

    $this->createOrder = function (OrderTypeEnum $orderTypeEnum) use ($contact, $address): Order {
        $order = Order::factory()->create([
            'address_invoice_id' => $address->getKey(),
            'contact_id' => $contact->getKey(),
            'currency_id' => Currency::default()->getKey(),
            'language_id' => $this->defaultLanguage->getKey(),
            'order_type_id' => OrderType::factory()->create([
                'order_type_enum' => $orderTypeEnum,
                'is_active' => true,
            ])->getKey(),
            'payment_type_id' => PaymentType::default()->getKey(),
            'price_list_id' => PriceList::default()->getKey(),
            'tenant_id' => $this->dbTenant->getKey(),
            'is_locked' => false,
        ]);

        CreateOrderPosition::make([
            'order_id' => $order->getKey(),
            'product_id' => Product::factory()->create(['vat_rate_id' => $this->vatRate->getKey()])->getKey(),
            'warehouse_id' => Warehouse::factory()->create()->getKey(),
            'name' => 'Goods',
            'vat_rate_id' => $this->vatRate->getKey(),
            'amount' => 1,
            'unit_price' => 100,
            'is_net' => true,
        ])
            ->validate()
            ->execute();

        return $order;
    };
});

test('a flat discount reduces the absolute total of an order', function (
    OrderTypeEnum $orderTypeEnum,
    string $discount,
    string $totalNet,
    string $totalGross
): void {
    $order = ($this->createOrder)($orderTypeEnum);

    CreateDiscount::make([
        'model_type' => morph_alias(Order::class),
        'model_id' => $order->getKey(),
        'discount' => $discount,
        'is_percentage' => false,
    ])
        ->validate()
        ->execute();

    $order->refresh()->calculatePrices()->save();

    expect($order->refresh())
        ->total_net_price->toEqual($totalNet)
        ->total_gross_price->toEqual($totalGross);
})->with([
    'order' => [OrderTypeEnum::Order, '10', '90.00', '107.10'],
    'purchase' => [OrderTypeEnum::Purchase, '10', '-90.00', '-107.10'],
    'purchase, stored negative' => [OrderTypeEnum::Purchase, '-10', '-90.00', '-107.10'],
    'refund' => [OrderTypeEnum::Refund, '10', '-90.00', '-107.10'],
]);
