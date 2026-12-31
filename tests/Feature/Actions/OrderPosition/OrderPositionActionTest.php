<?php

use FluxErp\Actions\OrderPosition\CreateOrderPosition;
use FluxErp\Actions\OrderPosition\DeleteOrderPosition;
use FluxErp\Actions\OrderPosition\FillOrderPositions;
use FluxErp\Actions\OrderPosition\UpdateOrderPosition;
use FluxErp\Enums\BundleTypeEnum;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\Price;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\Tag;
use FluxErp\Models\VatRate;
use FluxErp\Models\Warehouse;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Warehouse::factory()->create(['is_default' => true]);
    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $orderType = OrderType::factory()->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true]);
    $paymentType = PaymentType::factory()->hasAttached($this->dbTenant, relationship: 'tenants')->create();

    $this->order = Order::factory()->create([
        'order_type_id' => $orderType->getKey(),
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => $paymentType->getKey(),
        'price_list_id' => PriceList::factory()->create()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'is_locked' => false,
    ]);
    $this->vatRate = VatRate::factory()->create();
});

test('create order position with name', function (): void {
    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'name' => 'Custom Position',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 1,
        'unit_price' => 50.00,
    ])->validate()->execute();

    expect($position)
        ->toBeInstanceOf(OrderPosition::class)
        ->name->toBe('Custom Position');
});

test('create order position requires order_id', function (): void {
    CreateOrderPosition::assertValidationErrors(
        ['name' => 'Test'],
        'order_id'
    );
});

test('update order position', function (): void {
    $position = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);

    $updated = UpdateOrderPosition::make([
        'id' => $position->getKey(),
        'name' => 'Updated Position',
    ])->validate()->execute();

    expect($updated->name)->toBe('Updated Position');
});

test('delete order position', function (): void {
    $position = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);

    $result = DeleteOrderPosition::make(['id' => $position->getKey()])
        ->validate()->execute();

    expect($result)->toBeTrue();
});

test('group bundle product is not marked as free text when origin_position_id is set', function (): void {
    $product = Product::factory()->create([
        'bundle_type_enum' => BundleTypeEnum::Group,
    ]);

    $retoureType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    $parentOrder = $this->order;
    $parentPosition = OrderPosition::factory()->create([
        'order_id' => $parentOrder->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'amount' => 5,
        'signed_amount' => 5,
    ]);

    $childOrder = Order::factory()->create([
        'order_type_id' => $retoureType->getKey(),
        'parent_id' => $parentOrder->getKey(),
        'address_invoice_id' => $parentOrder->address_invoice_id,
        'contact_id' => $parentOrder->contact_id,
        'payment_type_id' => $parentOrder->payment_type_id,
        'price_list_id' => $parentOrder->price_list_id,
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => $parentOrder->currency_id,
        'language_id' => $parentOrder->language_id,
        'is_locked' => false,
    ]);

    $position = CreateOrderPosition::make([
        'order_id' => $childOrder->getKey(),
        'product_id' => $product->getKey(),
        'origin_position_id' => $parentPosition->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 1,
    ])
        ->validate()
        ->execute();

    expect($position->is_free_text)->toBeFalse();
});

test('origin position validation excludes soft deleted positions', function (): void {
    $retoureType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    $parentOrder = $this->order;
    $deletedPosition = OrderPosition::factory()->create([
        'order_id' => $parentOrder->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'amount' => 5,
        'deleted_at' => now(),
    ]);

    $childOrder = Order::factory()->create([
        'order_type_id' => $retoureType->getKey(),
        'parent_id' => $parentOrder->getKey(),
        'address_invoice_id' => $parentOrder->address_invoice_id,
        'contact_id' => $parentOrder->contact_id,
        'payment_type_id' => $parentOrder->payment_type_id,
        'price_list_id' => $parentOrder->price_list_id,
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => $parentOrder->currency_id,
        'language_id' => $parentOrder->language_id,
        'is_locked' => false,
    ]);

    CreateOrderPosition::assertValidationErrors([
        'order_id' => $childOrder->getKey(),
        'origin_position_id' => $deletedPosition->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 1,
    ], 'origin_position_id');
});

test('amount validation only runs when origin position exists in parent order', function (): void {
    $retoureType = OrderType::factory()->create([
        'order_type_enum' => OrderTypeEnum::Retoure,
        'is_active' => true,
    ]);

    $parentOrder = $this->order;
    $childOrder = Order::factory()->create([
        'order_type_id' => $retoureType->getKey(),
        'parent_id' => $parentOrder->getKey(),
        'address_invoice_id' => $parentOrder->address_invoice_id,
        'contact_id' => $parentOrder->contact_id,
        'payment_type_id' => $parentOrder->payment_type_id,
        'price_list_id' => $parentOrder->price_list_id,
        'tenant_id' => $this->dbTenant->getKey(),
        'currency_id' => $parentOrder->currency_id,
        'language_id' => $parentOrder->language_id,
        'is_locked' => false,
    ]);

    // Missing origin_position_id should fail on origin_position_id, not on amount
    CreateOrderPosition::assertValidationErrors([
        'order_id' => $childOrder->getKey(),
        'name' => 'Test Position',
        'vat_rate_id' => $this->vatRate->getKey(),
        'unit_price' => 10,
        'amount' => 999,
    ], 'origin_position_id');
});

test('clearing amount on free text group parent keeps child amounts', function (): void {
    $parent = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => true,
        'is_alternative' => false,
        'amount' => 4,
        'discount_percentage' => null,
    ]);

    $children = collect([4, 16])->map(fn (int $amount) => OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'parent_id' => $parent->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
        'amount' => $amount,
        'amount_bundle' => null,
        'discount_percentage' => null,
    ]));

    UpdateOrderPosition::make([
        'id' => $parent->getKey(),
        'name' => 'Changed Group Title',
        'amount' => 0,
    ])->validate()->execute();

    expect($children[0]->refresh()->amount)->toEqual(4.0)
        ->and($children[1]->refresh()->amount)->toEqual(16.0);
});

test('setting amount to null on free text group parent keeps child amounts', function (): void {
    $parent = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => true,
        'is_alternative' => false,
        'amount' => 4,
        'discount_percentage' => null,
    ]);

    $child = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'parent_id' => $parent->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
        'amount' => 4,
        'amount_bundle' => null,
        'discount_percentage' => null,
    ]);

    UpdateOrderPosition::make([
        'id' => $parent->getKey(),
        'name' => 'Changed Group Title',
        'amount' => null,
    ])->validate()->execute();

    expect($child->refresh()->amount)->toEqual(4.0);
});

test('changing amount on free text group parent rescales child amounts proportionally', function (): void {
    $parent = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => true,
        'is_alternative' => false,
        'amount' => 4,
        'discount_percentage' => null,
    ]);

    $children = collect([4, 16])->map(fn (int $amount) => OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'parent_id' => $parent->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
        'amount' => $amount,
        'amount_bundle' => null,
        'discount_percentage' => null,
    ]));

    UpdateOrderPosition::make([
        'id' => $parent->getKey(),
        'amount' => 8,
    ])->validate()->execute();

    expect($children[0]->refresh()->amount)->toEqual(8.0)
        ->and($children[1]->refresh()->amount)->toEqual(32.0);
});

test('clearing amount on bundle parent keeps bundle child amounts', function (): void {
    $parent = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
        'amount' => 2,
        'discount_percentage' => null,
    ]);

    $child = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'parent_id' => $parent->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
        'is_bundle_position' => true,
        'amount' => 6,
        'amount_bundle' => 3,
        'discount_percentage' => null,
    ]);

    UpdateOrderPosition::make([
        'id' => $parent->getKey(),
        'amount' => 0,
    ])->validate()->execute();

    expect($child->refresh()->amount)->toEqual(6.0);
});

test('changing amount on bundle parent rescales bundle children by amount bundle', function (): void {
    $parent = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
        'amount' => 2,
        'discount_percentage' => null,
    ]);

    $child = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'parent_id' => $parent->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
        'is_bundle_position' => true,
        'amount' => 6,
        'amount_bundle' => 3,
        'discount_percentage' => null,
    ]);

    UpdateOrderPosition::make([
        'id' => $parent->getKey(),
        'amount' => 5,
    ])->validate()->execute();

    expect($child->refresh()->amount)->toEqual(15.0);
});

test('setting negative amount on free text group parent keeps child amounts', function (): void {
    $parent = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => true,
        'is_alternative' => false,
        'amount' => 4,
        'discount_percentage' => null,
    ]);

    $child = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'parent_id' => $parent->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
        'amount' => 16,
        'amount_bundle' => null,
        'discount_percentage' => null,
    ]);

    UpdateOrderPosition::make([
        'id' => $parent->getKey(),
        'amount' => -1,
    ])->validate()->execute();

    expect($child->refresh()->amount)->toEqual(16.0);
});

test('rescale uses positive previous amount as baseline only', function (): void {
    $parent = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => true,
        'is_alternative' => false,
        'amount' => -2,
        'discount_percentage' => null,
    ]);

    $child = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'parent_id' => $parent->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_free_text' => false,
        'is_alternative' => false,
        'amount' => 16,
        'amount_bundle' => null,
        'discount_percentage' => null,
    ]);

    UpdateOrderPosition::make([
        'id' => $parent->getKey(),
        'amount' => 4,
    ])->validate()->execute();

    expect($child->refresh()->amount)->toEqual(16.0);
});

test('the performance period falls back to the order', function (): void {
    $this->order->update([
        'system_delivery_date' => '2026-07-01',
        'system_delivery_date_end' => '2026-07-31',
    ]);

    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'name' => 'Ohne eigenen Zeitraum',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 1,
        'unit_price' => 50.00,
    ])->validate()->execute();

    expect($position->system_delivery_date)->toBeNull()
        ->and($position->performance_period_start->toDateString())->toBe('2026-07-01')
        ->and($position->performance_period_end->toDateString())->toBe('2026-07-31');
});

test('an own performance period wins over the order', function (): void {
    $this->order->update([
        'system_delivery_date' => '2026-07-01',
        'system_delivery_date_end' => '2026-07-31',
    ]);

    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'name' => 'Mit eigenem Zeitraum',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 1,
        'unit_price' => 50.00,
        'system_delivery_date' => '2026-09-01',
        'system_delivery_date_end' => '2026-09-30',
    ])->validate()->execute();

    expect($position->performance_period_start->toDateString())->toBe('2026-09-01')
        ->and($position->performance_period_end->toDateString())->toBe('2026-09-30');
});

test('an own start without an end does not borrow the end of the order', function (): void {
    $this->order->update([
        'system_delivery_date' => '2026-07-01',
        'system_delivery_date_end' => '2026-07-31',
    ]);

    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'name' => 'Nur Startdatum',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 1,
        'unit_price' => 50.00,
        'system_delivery_date' => '2026-09-01',
    ])->validate()->execute();

    expect($position->performance_period_start->toDateString())->toBe('2026-09-01')
        ->and($position->performance_period_end)->toBeNull();
});

test('the performance period end may not precede its start', function (): void {
    CreateOrderPosition::assertValidationErrors(
        [
            'order_id' => $this->order->getKey(),
            'name' => 'Falscher Zeitraum',
            'vat_rate_id' => $this->vatRate->getKey(),
            'amount' => 1,
            'unit_price' => 50.00,
            'system_delivery_date' => '2026-09-30',
            'system_delivery_date_end' => '2026-09-01',
        ],
        'system_delivery_date_end'
    );
});

test('fill order positions defaults simulate to filling them', function (): void {
    $result = FillOrderPositions::make([
        'order_id' => $this->order->getKey(),
        'order_positions' => [[
            'order_id' => $this->order->getKey(),
            'name' => 'Chili con Carne',
            'vat_rate_id' => $this->vatRate->getKey(),
            'amount' => 2,
            'unit_price' => 4.90,
        ]],
    ])->validate()->execute();

    expect($result)->toBeArray()
        ->and(OrderPosition::query()->where('order_id', $this->order->getKey())->count())->toBe(1);
});

test('fill order positions still simulates when asked to', function (): void {
    FillOrderPositions::make([
        'order_id' => $this->order->getKey(),
        'simulate' => true,
        'order_positions' => [[
            'order_id' => $this->order->getKey(),
            'name' => 'Chili con Carne',
            'vat_rate_id' => $this->vatRate->getKey(),
            'amount' => 2,
            'unit_price' => 4.90,
        ]],
    ])->validate()->execute();

    expect(OrderPosition::query()->where('order_id', $this->order->getKey())->count())->toBe(0);
});

test('create order position recalculates the order when asked to', function (): void {
    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'name' => 'Recalculated Position',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 2,
        'unit_price' => 50.00,
        'recalculate_order' => true,
    ])->validate()->execute();

    $order = $this->order->refresh();

    expect($order->total_net_price)
        ->toEqual(bcround($position->total_net_price, 2));
});

test('create order position leaves the order totals alone by default', function (): void {
    $totalNetPrice = $this->order->refresh()->total_net_price;

    CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'name' => 'Untouched Position',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 2,
        'unit_price' => 50.00,
    ])->validate()->execute();

    expect($this->order->refresh()->total_net_price)->toEqual($totalNetPrice);
});

test('update order position recalculates the order when asked to', function (): void {
    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'name' => 'Recalculated Position',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 1,
        'unit_price' => 50.00,
    ])->validate()->execute();

    $updated = UpdateOrderPosition::make([
        'id' => $position->getKey(),
        'amount' => 3,
        'recalculate_order' => true,
    ])->validate()->execute();

    $order = $this->order->refresh();

    expect($order->total_net_price)
        ->toEqual(bcround($updated->total_net_price, 2));
});

test('delete order position recalculates the order when asked to', function (): void {
    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'name' => 'Deleted Position',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 2,
        'unit_price' => 50.00,
        'recalculate_order' => true,
    ])->validate()->execute();

    DeleteOrderPosition::make([
        'id' => $position->getKey(),
        'recalculate_order' => true,
    ])->validate()->execute();

    $order = $this->order->refresh();

    expect($order->total_net_price)->toEqual(bcround(0, 2));
});

test('swapping the product on a position takes the price of the new product', function (): void {
    $priceListId = $this->order->price_list_id;

    $cheap = Product::factory()->create(['vat_rate_id' => $this->vatRate->getKey()]);
    Price::factory()->create([
        'price_list_id' => $priceListId,
        'product_id' => $cheap->getKey(),
        'price' => 5.90,
    ]);

    $expensive = Product::factory()->create(['vat_rate_id' => $this->vatRate->getKey()]);
    Price::factory()->create([
        'price_list_id' => $priceListId,
        'product_id' => $expensive->getKey(),
        'price' => 12.90,
    ]);

    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'product_id' => $cheap->getKey(),
        'amount' => 1,
    ])
        ->validate()
        ->execute();

    expect((float) $position->unit_price)->toBe(5.90);

    $updated = UpdateOrderPosition::make([
        'id' => $position->getKey(),
        'product_id' => $expensive->getKey(),
    ])
        ->validate()
        ->execute();

    expect((float) $updated->unit_price)->toBe(12.90)
        ->and($updated->product_id)->toBe($expensive->getKey());
});

test('a price given with the new product wins over the price list', function (): void {
    $priceListId = $this->order->price_list_id;

    $product = Product::factory()->create(['vat_rate_id' => $this->vatRate->getKey()]);
    Price::factory()->create([
        'price_list_id' => $priceListId,
        'product_id' => $product->getKey(),
        'price' => 5.90,
    ]);

    $other = Product::factory()->create(['vat_rate_id' => $this->vatRate->getKey()]);
    Price::factory()->create([
        'price_list_id' => $priceListId,
        'product_id' => $other->getKey(),
        'price' => 12.90,
    ]);

    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'product_id' => $product->getKey(),
        'amount' => 1,
    ])
        ->validate()
        ->execute();

    $updated = UpdateOrderPosition::make([
        'id' => $position->getKey(),
        'product_id' => $other->getKey(),
        'unit_price' => 9.99,
    ])
        ->validate()
        ->execute();

    expect((float) $updated->unit_price)->toBe(9.99);
});

test('a product without a price in the list leaves the position as it was', function (): void {
    $priceListId = $this->order->price_list_id;

    $priced = Product::factory()->create(['vat_rate_id' => $this->vatRate->getKey()]);
    Price::factory()->create([
        'price_list_id' => $priceListId,
        'product_id' => $priced->getKey(),
        'price' => 5.90,
    ]);

    $unpriced = Product::factory()->create(['vat_rate_id' => $this->vatRate->getKey()]);

    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'product_id' => $priced->getKey(),
        'amount' => 1,
    ])
        ->validate()
        ->execute();

    $updated = UpdateOrderPosition::make([
        'id' => $position->getKey(),
        'product_id' => $unpriced->getKey(),
    ])
        ->validate()
        ->execute();

    expect((float) $updated->unit_price)->toBe(5.90)
        ->and($updated->product_id)->toBe($unpriced->getKey());
});

test('changing only the price list takes the price of that list', function (): void {
    $product = Product::factory()->create(['vat_rate_id' => $this->vatRate->getKey()]);

    Price::factory()->create([
        'price_list_id' => $this->order->price_list_id,
        'product_id' => $product->getKey(),
        'price' => 5.90,
    ]);

    $otherList = PriceList::factory()->create([
        'is_net' => PriceList::query()->whereKey($this->order->price_list_id)->value('is_net'),
    ]);
    Price::factory()->create([
        'price_list_id' => $otherList->getKey(),
        'product_id' => $product->getKey(),
        'price' => 12.90,
    ]);

    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'product_id' => $product->getKey(),
        'amount' => 1,
    ])
        ->validate()
        ->execute();

    expect((float) $position->unit_price)->toBe(5.90);

    $updated = UpdateOrderPosition::make([
        'id' => $position->getKey(),
        'price_list_id' => $otherList->getKey(),
    ])
        ->validate()
        ->execute();

    expect((float) $updated->unit_price)->toBe(12.90);
});

test('create order position attaches the tags given by id', function (): void {
    $tag = Tag::factory()->create(['type' => morph_alias(OrderPosition::class)]);

    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'name' => 'Tagged Position',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 1,
        'unit_price' => 10,
        'tags' => [$tag->getKey()],
    ])
        ->validate()
        ->execute();

    expect($position->tags()->pluck('tags.id')->all())->toBe([$tag->getKey()])
        ->and(Tag::query()->count())->toBe(1);
});

test('update order position syncs the tags given by id', function (): void {
    $kept = Tag::factory()->create(['type' => morph_alias(OrderPosition::class)]);
    $added = Tag::factory()->create(['type' => morph_alias(OrderPosition::class)]);
    $position = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
    $position->attachTag($kept);

    UpdateOrderPosition::make([
        'id' => $position->getKey(),
        'tags' => [$kept->getKey(), $added->getKey()],
    ])
        ->validate()
        ->execute();

    expect($position->tags()->pluck('tags.id')->sort()->values()->all())
        ->toBe([$kept->getKey(), $added->getKey()])
        ->and(Tag::query()->count())->toBe(2);
});

test('update order position without tags keeps the existing tags', function (): void {
    $tag = Tag::factory()->create(['type' => morph_alias(OrderPosition::class)]);
    $position = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'vat_rate_id' => $this->vatRate->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
    $position->attachTag($tag);

    UpdateOrderPosition::make([
        'id' => $position->getKey(),
        'name' => 'Renamed',
    ])
        ->validate()
        ->execute();

    expect($position->tags()->pluck('tags.id')->all())->toBe([$tag->getKey()]);
});

test('create order position takes the vat rate of its product', function (?float $vatRatePercentage): void {
    $vatRate = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $product = Product::factory()->create(['vat_rate_id' => $vatRate->getKey()]);

    $orderPosition = CreateOrderPosition::make(array_filter([
        'order_id' => $this->order->getKey(),
        'product_id' => $product->getKey(),
        'amount' => 1,
        'unit_price' => 100,
        'is_net' => true,
        'vat_rate_percentage' => $vatRatePercentage,
    ], fn (mixed $value): bool => ! is_null($value)))
        ->validate()
        ->execute();

    expect($orderPosition->vat_rate_id)->toBe($vatRate->getKey())
        ->and((float) $orderPosition->vat_rate_percentage)->toEqual(0.07)
        ->and((float) $orderPosition->total_gross_price)->toEqual(107.0);
})->with([
    'without percentage' => [null],
    'with matching percentage' => [0.07],
]);

test('create order position keeps a percentage differing from the vat rate of its product', function (): void {
    $product = Product::factory()->create([
        'vat_rate_id' => VatRate::factory()->create(['rate_percentage' => 0.19])->getKey(),
    ]);

    $orderPosition = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'product_id' => $product->getKey(),
        'amount' => 1,
        'unit_price' => 100,
        'is_net' => true,
        'vat_rate_percentage' => 0.07,
    ])
        ->validate()
        ->execute();

    expect($orderPosition->vat_rate_id)->toBeNull()
        ->and((float) $orderPosition->vat_rate_percentage)->toEqual(0.07)
        ->and((float) $orderPosition->total_gross_price)->toEqual(107.0);
});

test('fill order positions only takes position ids of its own order', function (): void {
    $foreignOrder = Order::factory()->create($this->order->only([
        'order_type_id',
        'address_invoice_id',
        'contact_id',
        'payment_type_id',
        'price_list_id',
        'tenant_id',
        'currency_id',
        'language_id',
        'is_locked',
    ]));
    $position = fn (Order $order): OrderPosition => CreateOrderPosition::make([
        'order_id' => $order->getKey(),
        'name' => 'Chili con Carne',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 1,
        'unit_price' => 4.90,
    ])->validate()->execute();
    $own = $position($this->order);
    $foreign = $position($foreignOrder);
    $fill = fn (OrderPosition $orderPosition) => FillOrderPositions::make([
        'order_id' => $this->order->getKey(),
        'order_positions' => [[
            'id' => $orderPosition->getKey(),
            'order_id' => $this->order->getKey(),
            'name' => 'Chili sin Carne',
            'vat_rate_id' => $this->vatRate->getKey(),
            'amount' => 3,
            'unit_price' => 4.90,
        ]],
    ])->validate()->execute();

    expect(fn () => $fill($foreign))->toThrow(ValidationException::class)
        ->and($foreign->refresh()->order_id)->toBe($foreignOrder->getKey())
        ->and($foreign->name)->toBe('Chili con Carne');

    $fill($own);

    expect($own->refresh()->name)->toBe('Chili sin Carne')
        ->and(bccomp($own->amount, '3', 2))->toBe(0);
});

test('fill order positions rejects foreign ids among children', function (): void {
    $foreignOrder = Order::factory()->create($this->order->only([
        'order_type_id',
        'address_invoice_id',
        'contact_id',
        'payment_type_id',
        'price_list_id',
        'tenant_id',
        'currency_id',
        'language_id',
        'is_locked',
    ]));
    $position = fn (Order $order): OrderPosition => CreateOrderPosition::make([
        'order_id' => $order->getKey(),
        'name' => 'Menu',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 1,
        'unit_price' => 4.90,
    ])->validate()->execute();
    $parent = $position($this->order);
    $foreign = $position($foreignOrder);
    $fill = fn (array $child) => FillOrderPositions::make([
        'order_id' => $this->order->getKey(),
        'order_positions' => [[
            'id' => $parent->getKey(),
            'order_id' => $this->order->getKey(),
            'name' => 'Menu',
            'vat_rate_id' => $this->vatRate->getKey(),
            'amount' => 1,
            'unit_price' => 4.90,
            'children' => [array_merge([
                'order_id' => $this->order->getKey(),
                'name' => 'Dessert',
                'vat_rate_id' => $this->vatRate->getKey(),
                'amount' => 1,
                'unit_price' => 2.50,
            ], $child)],
        ]],
    ])->validate()->execute();

    expect(fn () => $fill(['id' => $foreign->getKey()]))->toThrow(ValidationException::class)
        ->and($foreign->refresh()->order_id)->toBe($foreignOrder->getKey())
        ->and($foreign->parent_id)->toBeNull();
});

test('fill order positions validates bundle children against the order', function (): void {
    $foreignOrder = Order::factory()->create($this->order->only([
        'order_type_id',
        'address_invoice_id',
        'contact_id',
        'payment_type_id',
        'price_list_id',
        'tenant_id',
        'currency_id',
        'language_id',
        'is_locked',
    ]));
    $bundle = Product::factory()->create(['is_bundle' => true]);
    $component = Product::factory()->create();
    $parent = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'name' => 'Menu',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 1,
        'unit_price' => 4.90,
    ])->validate()->execute();
    $foreign = CreateOrderPosition::make([
        'order_id' => $foreignOrder->getKey(),
        'name' => 'Dessert',
        'vat_rate_id' => $this->vatRate->getKey(),
        'amount' => 1,
        'unit_price' => 2.50,
    ])->validate()->execute();
    $fill = fn (array $child, ?int $parentId) => FillOrderPositions::make([
        'order_id' => $this->order->getKey(),
        'order_positions' => [array_filter([
            'id' => $parentId,
            'order_id' => $this->order->getKey(),
            'product_id' => $bundle->getKey(),
            'name' => 'Menu',
            'vat_rate_id' => $this->vatRate->getKey(),
            'warehouse_id' => Warehouse::query()->where('is_default', true)->value('id'),
            'amount' => 1,
            'unit_price' => 4.90,
            'children' => [array_merge([
                'order_id' => $this->order->getKey(),
                'product_id' => $component->getKey(),
                'name' => 'Dessert',
                'amount' => 1,
                'amount_bundle' => 1,
                'is_free_text' => true,
                'is_bundle_position' => true,
            ], $child)],
        ])],
    ])->validate()->execute();
    $errorKeys = function (Closure $callback): string {
        try {
            $callback();
        } catch (ValidationException $e) {
            return implode(',', array_keys(Arr::dot($e->errors())));
        }

        return '';
    };

    expect($errorKeys(fn () => $fill(['id' => $foreign->getKey()], $parent->getKey())))
        ->toBe($parent->getKey() . '.0.0.id.0')
        ->and($errorKeys(fn () => $fill(['id' => $foreign->getKey()], null)))
        ->toBe('0.0.0.id.0')
        ->and($errorKeys(fn () => $fill(['order_id' => $foreignOrder->getKey()], $parent->getKey())))
        ->toBe($parent->getKey() . '.0.0.order_id.0')
        ->and($foreign->refresh()->order_id)->toBe($foreignOrder->getKey())
        ->and($foreign->name)->toBe('Dessert')
        ->and($foreign->parent_id)->toBeNull()
        ->and($foreignOrder->orderPositions()->count())->toBe(1);

    $fill([], $parent->getKey());
    $child = $parent->refresh()->children()->sole();

    $fill(['id' => $child->getKey(), 'order_id' => null, 'name' => 'Pudding'], $parent->getKey());

    expect($child->refresh()->name)->toBe('Pudding')
        ->and($child->order_id)->toBe($this->order->getKey())
        ->and($parent->children()->sole()->getKey())->toBe($child->getKey());
});

test('fill order positions creates plain children', function (): void {
    $result = FillOrderPositions::make([
        'order_id' => $this->order->getKey(),
        'order_positions' => [[
            'order_id' => $this->order->getKey(),
            'name' => 'Menu',
            'vat_rate_id' => $this->vatRate->getKey(),
            'amount' => 1,
            'unit_price' => 4.90,
            'children' => [[
                'order_id' => $this->order->getKey(),
                'name' => 'Dessert',
                'vat_rate_id' => $this->vatRate->getKey(),
                'amount' => 2,
                'unit_price' => 2.50,
            ]],
        ]],
    ])->validate()->execute();

    $parent = OrderPosition::query()
        ->where('order_id', $this->order->getKey())
        ->whereNull('parent_id')
        ->sole();
    $child = OrderPosition::query()->where('parent_id', $parent->getKey())->sole();

    expect($parent->name)->toBe('Menu')
        ->and($child->name)->toBe('Dessert')
        ->and(bccomp($child->amount, '2', 2))->toBe(0)
        ->and($child->is_bundle_position)->toBeFalse()
        ->and(data_get($result, '0.children.0.name'))->toBe('Dessert');
});

test('swapping the product keeps the tax exemption of the order', function (): void {
    $exemption = VatRate::factory()->create(['rate_percentage' => 0, 'is_tax_exemption' => true]);
    $productVatRate = VatRate::factory()->create(['rate_percentage' => 0.07]);
    [$product, $otherProduct] = Product::factory()
        ->count(2)
        ->create(['vat_rate_id' => $productVatRate->getKey()]);
    $this->order->update(['vat_rate_id' => $exemption->getKey()]);

    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'product_id' => $product->getKey(),
        'amount' => 1,
        'unit_price' => 85,
        'is_net' => true,
    ])->validate()->execute();

    // The order screen sends the exemption along although it did not change
    $position = UpdateOrderPosition::make([
        'id' => $position->getKey(),
        'product_id' => $otherProduct->getKey(),
        'vat_rate_id' => $exemption->getKey(),
        'unit_price' => 85,
        'is_net' => true,
    ])->validate()->execute()->refresh();

    expect($position->product_id)->toBe($otherProduct->getKey())
        ->and($position->vat_rate_id)->toBe($exemption->getKey())
        ->and(bccomp($position->vat_rate_percentage, 0, 9))->toBe(0)
        ->and(bccomp($position->total_net_price, 85, 9))->toBe(0)
        ->and(bccomp($position->total_gross_price, 85, 9))->toBe(0);
});

test('swapping the product takes the vat rate of the new product without a tax exemption', function (): void {
    [$vatRate, $otherVatRate] = [
        VatRate::factory()->create(['rate_percentage' => 0.19]),
        VatRate::factory()->create(['rate_percentage' => 0.07]),
    ];
    $product = Product::factory()->create(['vat_rate_id' => $vatRate->getKey()]);
    $otherProduct = Product::factory()->create(['vat_rate_id' => $otherVatRate->getKey()]);

    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'product_id' => $product->getKey(),
        'amount' => 1,
        'unit_price' => 100,
        'is_net' => true,
    ])->validate()->execute();

    $position = UpdateOrderPosition::make([
        'id' => $position->getKey(),
        'product_id' => $otherProduct->getKey(),
        'unit_price' => 100,
        'is_net' => true,
    ])->validate()->execute()->refresh();

    expect($position->vat_rate_id)->toBe($otherVatRate->getKey())
        ->and(bccomp($position->total_gross_price, 107, 9))->toBe(0);
});

test('saving a taxed position with the tax exemption of the order removes the vat', function (): void {
    $exemption = VatRate::factory()->create(['rate_percentage' => 0, 'is_tax_exemption' => true]);
    $productVatRate = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $product = Product::factory()->create(['vat_rate_id' => $productVatRate->getKey()]);

    $position = CreateOrderPosition::make([
        'order_id' => $this->order->getKey(),
        'product_id' => $product->getKey(),
        'amount' => 1,
        'unit_price' => 85,
        'is_net' => true,
    ])->validate()->execute();
    $this->order->update(['vat_rate_id' => $exemption->getKey()]);

    $position = UpdateOrderPosition::make([
        'id' => $position->getKey(),
        'product_id' => $product->getKey(),
        'vat_rate_id' => $exemption->getKey(),
        'unit_price' => 85,
        'is_net' => true,
    ])->validate()->execute()->refresh();

    expect($position->vat_rate_id)->toBe($exemption->getKey())
        ->and(bccomp($position->total_gross_price, 85, 9))->toBe(0);
});
