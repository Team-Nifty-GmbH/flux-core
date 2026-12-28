<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\VatRate;
use FluxErp\View\Printing\Order\FinalInvoice;

beforeEach(function (): void {
    $contact = Contact::factory()->create();
    $address = Address::factory()->create(['contact_id' => $contact->getKey()]);
    $this->vatRate = VatRate::factory()->create(['rate_percentage' => 0.19]);
    $this->orderAttributes = [
        'tenant_id' => $this->dbTenant->getKey(),
        'contact_id' => $contact->getKey(),
        'address_invoice_id' => $address->getKey(),
        'language_id' => Language::factory()->create()->getKey(),
        'currency_id' => Currency::factory()->create()->getKey(),
        'price_list_id' => PriceList::factory()->create(['is_net' => true])->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
            ->create()
            ->getKey(),
    ];

    $this->makeOrder = function (OrderTypeEnum $type, string $net, string $vat, ?Order $parent = null): Order {
        $order = Order::factory()->create(array_merge($this->orderAttributes, [
            'order_type_id' => OrderType::factory()->create(['order_type_enum' => $type])->getKey(),
            'parent_id' => $parent?->getKey(),
        ]));

        $order->forceFill([
            'total_net_price' => $net,
            'total_gross_price' => bcadd($net, $vat, 2),
            'total_vats' => [[
                'vat_rate_id' => $this->vatRate->getKey(),
                'vat_rate_percentage' => '0.19',
                'total_net_price' => $net,
                'total_vat_price' => $vat,
            ]],
        ])->saveQuietly();

        return $order->refresh();
    };
});

test('a vat cent left by rounded down payments stays in the vat totals', function (): void {
    // Each half has 9.595 VAT, rounded up twice that is one cent more than the VAT of the whole.
    $order = ($this->makeOrder)(OrderTypeEnum::Order, '101.00', '19.19');
    ($this->makeOrder)(OrderTypeEnum::SplitOrder, '50.50', '9.60', $order);
    ($this->makeOrder)(OrderTypeEnum::SplitOrder, '50.50', '9.60', $order);

    app(FinalInvoice::class, ['order' => $order]);

    expect(bccomp($order->total_net_price, 0, 2))->toBe(0)
        ->and(bccomp($order->total_gross_price, '-0.01', 2))->toBe(0)
        ->and($order->total_vats)->toHaveCount(1)
        ->and(data_get($order->total_vats, '0.vat_rate_id'))->toBe($this->vatRate->getKey())
        ->and(bccomp(data_get($order->total_vats, '0.total_vat_price'), '-0.01', 2))->toBe(0);
});

test('a vat rate the down payments cover completely leaves the vat totals', function (): void {
    $order = ($this->makeOrder)(OrderTypeEnum::Order, '100.00', '19.00');
    ($this->makeOrder)(OrderTypeEnum::SplitOrder, '100.00', '19.00', $order);

    app(FinalInvoice::class, ['order' => $order]);

    expect(bccomp($order->total_gross_price, 0, 2))->toBe(0)
        ->and($order->total_vats)->toBe([]);
});
