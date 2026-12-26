<?php

use FluxErp\Actions\Order\ReplicateOrder;
use FluxErp\Actions\OrderPosition\CreateOrderPosition;
use FluxErp\Actions\StockPosting\CreateStockPosting;
use FluxErp\Actions\StockPosting\CreateStockPostingsFromOrder;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\VatRate;
use FluxErp\Models\Warehouse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->warehouse = Warehouse::factory()->create(['is_default' => true]);
    $contact = Contact::factory()->create(['has_delivery_lock' => false, 'credit_line' => null]);
    $this->address = Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'is_main_address' => true,
    ]);

    $this->createOrder = fn (OrderTypeEnum $type, array $attributes = []): Order => Order::factory()->create(
        array_merge(
            [
                'address_invoice_id' => $this->address->getKey(),
                'contact_id' => $contact->getKey(),
                'currency_id' => Currency::default()->getKey(),
                'language_id' => $this->defaultLanguage->getKey(),
                'order_type_id' => ($this->createOrderType)($type)->getKey(),
                'payment_type_id' => PaymentType::default()->getKey(),
                'price_list_id' => PriceList::default()->getKey(),
                'tenant_id' => $this->dbTenant->getKey(),
                'is_locked' => false,
            ],
            $attributes
        )
    );
    $this->createOrderType = fn (OrderTypeEnum $type): OrderType => OrderType::factory()->create([
        'order_type_enum' => $type,
        'is_active' => true,
    ]);

    $this->product = Product::factory()->create(['is_service' => false, 'is_lot_tracked' => false]);
    $this->order = ($this->createOrder)(OrderTypeEnum::Order);
    $this->position = OrderPosition::factory()->create([
        'order_id' => $this->order->getKey(),
        'product_id' => $this->product->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'vat_rate_id' => VatRate::default()->getKey(),
        'warehouse_id' => $this->warehouse->getKey(),
        'amount' => 2,
        'signed_amount' => 2,
        'unit_net_price' => 100,
        'unit_gross_price' => 119,
        'is_free_text' => false,
        'is_bundle_position' => false,
    ]);

    Product::factory()->create(['parent_id' => $this->product->getKey(), 'is_active' => true]);

    $this->replicate = function (OrderTypeEnum $type): Order {
        if ($type !== OrderTypeEnum::SplitOrder) {
            $this->order->forceFill(['invoice_number' => Str::random(), 'is_locked' => true])->saveQuietly();
        }

        return ReplicateOrder::make([
            'id' => $this->order->getKey(),
            'address_invoice_id' => $this->address->getKey(),
            'order_type_id' => ($this->createOrderType)($type)->getKey(),
            'order_positions' => [['id' => $this->position->getKey(), 'amount' => 1]],
        ])
            ->validate()
            ->execute();
    };
});

test('carries over a position whose product became a variant parent', function (OrderTypeEnum $type): void {
    $position = ($this->replicate)($type)->orderPositions()->sole();

    expect($position->product_id)->toBe($this->product->getKey())
        ->and($position->created_from_id)->toBe($this->position->getKey())
        ->and(bccomp($position->amount, 1))->toBe(0);
})->with([
    'retoure' => OrderTypeEnum::Retoure,
    'refund' => OrderTypeEnum::Refund,
    'split order' => OrderTypeEnum::SplitOrder,
]);

test('books a returned variant parent back to the same product', function (): void {
    $retoure = ($this->replicate)(OrderTypeEnum::Retoure);

    CreateStockPostingsFromOrder::make(['id' => $retoure->getKey()])->validate()->execute();

    $posting = $retoure->orderPositions()->sole()->stockPostings()->sole();

    expect($posting->product_id)->toBe($this->product->getKey())
        ->and(bccomp($posting->posting, 1))->toBe(0);
});

test('still rejects a variant parent when copying into a regular order', function (): void {
    ($this->replicate)(OrderTypeEnum::Order);
})->throws(ValidationException::class);

test('still rejects a variant parent on a new position', function (array $data): void {
    $retoure = ($this->createOrder)(OrderTypeEnum::Retoure, ['parent_id' => $this->order->getKey()]);

    CreateOrderPosition::assertValidationErrors(
        array_merge(
            [
                'order_id' => $retoure->getKey(),
                'product_id' => $this->product->getKey(),
                'amount' => 1,
                'unit_price' => 100,
                'is_net' => true,
            ],
            $data
        ),
        'product_id'
    );
})->with([
    'without a source position' => fn (): array => [],
    'on a regular order' => fn (): array => [
        'order_id' => $this->order->getKey(),
        'created_from_id' => $this->position->getKey(),
    ],
    'with a source position of another product' => fn (): array => [
        'created_from_id' => OrderPosition::factory()->create([
            'order_id' => $this->order->getKey(),
            'product_id' => Product::factory()->create()->getKey(),
            'tenant_id' => $this->dbTenant->getKey(),
            'vat_rate_id' => VatRate::default()->getKey(),
        ])->getKey(),
    ],
    'with a source position of another order' => fn (): array => [
        'created_from_id' => OrderPosition::factory()->create([
            'order_id' => ($this->createOrder)(OrderTypeEnum::Order)->getKey(),
            'product_id' => $this->product->getKey(),
            'tenant_id' => $this->dbTenant->getKey(),
            'vat_rate_id' => VatRate::default()->getKey(),
        ])->getKey(),
    ],
]);

test('still rejects stock postings for a variant parent outside of carried over positions', function (): void {
    $posting = [
        'warehouse_id' => $this->warehouse->getKey(),
        'product_id' => $this->product->getKey(),
        'posting' => 1,
    ];

    CreateStockPosting::assertValidationErrors($posting, 'product_id');
    CreateStockPosting::assertValidationErrors(
        array_merge($posting, ['order_position_id' => $this->position->getKey()]),
        'product_id'
    );
});
