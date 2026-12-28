<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Livewire\Widgets\RevenuePurchasesProfitChart;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(RevenuePurchasesProfitChart::class)
        ->assertOk();
});

test('a custom range over many years is grouped by year', function (): void {
    $this->travelTo('2026-12-23 10:00:00');

    $component = Livewire::test(RevenuePurchasesProfitChart::class)
        ->call('onDashboardParamsUpdated', [
            'timeFrame' => TimeFrameEnum::Custom,
            'dateRange' => ['2010-08-01', '2026-12-23'],
        ])
        ->assertOk();

    expect($component->get('xaxis.categories'))->toEqual(range(2010, 2026));
});

test('a value stays in its own month when other months are empty', function (): void {
    $this->travelTo('2026-12-23 10:00:00');

    $contact = Contact::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create();

    Order::factory()->create([
        'address_invoice_id' => Address::factory()
            ->create(['contact_id' => $contact->getKey(), 'is_main_address' => true])
            ->getKey(),
        'contact_id' => $contact->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'order_type_id' => OrderType::factory()
            ->create(['order_type_enum' => OrderTypeEnum::Order, 'is_active' => true, 'is_hidden' => false])
            ->getKey(),
        'payment_type_id' => PaymentType::factory()->create(['is_active' => true])->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'tenant_id' => $this->dbTenant->getKey(),
        'invoice_date' => '2026-03-05',
        'invoice_number' => 'INV-1',
        'total_net_price' => 100,
    ]);

    $component = Livewire::test(RevenuePurchasesProfitChart::class)
        ->set('timeFrame', TimeFrameEnum::ThisYear)
        ->call('calculateChart');

    $categories = $component->get('xaxis.categories');
    [$revenue, $purchases, $profit] = array_map(
        fn (array $series): array => array_map(floatval(...), array_combine($categories, $series['data'])),
        $component->get('series')
    );

    expect($categories)->toHaveCount(12)
        ->and(array_filter($revenue))->toBe(['2026-03' => 100.0])
        ->and(array_filter($purchases))->toBe([])
        ->and(array_filter($profit))->toBe(['2026-03' => 100.0]);
});
