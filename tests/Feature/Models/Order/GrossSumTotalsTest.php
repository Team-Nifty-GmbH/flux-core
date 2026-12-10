<?php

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

    $this->warehouse = Warehouse::factory()->create();
    $this->reduced = VatRate::factory()->create(['rate_percentage' => 0.07]);
    $this->standard = VatRate::factory()->create(['rate_percentage' => 0.19]);

    $this->order = Order::factory()->create([
        'address_invoice_id' => $address->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'is_locked' => false,
    ]);

    $this->addPosition = function (VatRate $vatRate, string $unitPrice, bool $isNet): void {
        CreateOrderPosition::make([
            'order_id' => $this->order->getKey(),
            'product_id' => Product::factory()->create(['vat_rate_id' => $vatRate->getKey()])->getKey(),
            'warehouse_id' => $this->warehouse->getKey(),
            'name' => 'Goods',
            'vat_rate_id' => $vatRate->getKey(),
            'amount' => 1,
            'unit_price' => $unitPrice,
            'is_net' => $isNet,
        ])
            ->validate()
            ->execute();
    };

    $this->recalculate = function (): Order {
        $order = $this->order->refresh();
        $order->calculatePrices()->save();

        return $order->refresh();
    };

    $this->vatOf = fn (Order $order, VatRate $vatRate): array => collect($order->total_vats)
        ->firstWhere('vat_rate_id', $vatRate->getKey());
});

test('gross positions total to the sum of their gross prices', function (
    string $standardGross,
    string $reducedGross,
    string $totalGross,
    string $standardVat,
    string $reducedVat,
    string $totalNet
): void {
    ($this->addPosition)($this->standard, $standardGross, false);
    ($this->addPosition)($this->reduced, $reducedGross, false);

    $order = ($this->recalculate)();

    expect(bcround($order->total_gross_price, 2))->toEqual($totalGross)
        ->and(bcround(($this->vatOf)($order, $this->standard)['total_vat_price'], 2))->toEqual($standardVat)
        ->and(bcround(($this->vatOf)($order, $this->reduced)['total_vat_price'], 2))->toEqual($reducedVat)
        ->and(bcround($order->total_net_price, 2))->toEqual($totalNet)
        ->and(bcround($order->total_position_discount_flat, 2))->toEqual('0.00');
})->with([
    'net sum rounds up' => ['1.00', '1.15', '2.15', '0.16', '0.08', '1.91'],
    'net sum rounds down' => ['1.01', '1.13', '2.14', '0.16', '0.07', '1.91'],
]);

test('net positions keep the net sum method', function (): void {
    ($this->addPosition)($this->standard, '1.00', true);
    ($this->addPosition)($this->reduced, '1.15', true);

    $order = ($this->recalculate)();

    expect(bcround($order->total_net_price, 2))->toEqual('2.15')
        ->and(bcround(($this->vatOf)($order, $this->standard)['total_vat_price'], 2))->toEqual('0.19')
        ->and(bcround(($this->vatOf)($order, $this->reduced)['total_vat_price'], 2))->toEqual('0.08')
        ->and(bcround($order->total_gross_price, 2))->toEqual('2.42');
});
