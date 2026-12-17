<?php

use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Livewire\Product\ExpiringStockList;
use FluxErp\Models\Lot;
use FluxErp\Models\Product;
use FluxErp\Models\StockPosting;
use FluxErp\Models\Warehouse;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 10, 7)->startOfDay()->addHours(10));

    $this->warehouse = Warehouse::factory()->create();
    $this->product = Product::factory()->create();

    $this->layerExpiringIn = function (int $days): StockPosting {
        $lot = Lot::factory()->create([
            'product_id' => $this->product->getKey(),
            'expires_at' => now()->addDays($days)->toDateString(),
        ]);

        return StockPosting::factory()->create([
            'warehouse_id' => $this->warehouse->getKey(),
            'product_id' => $this->product->getKey(),
            'lot_id' => $lot->getKey(),
            'posting' => 10,
            'remaining_stock' => 10,
        ]);
    };
});

test('renders successfully', function (): void {
    Livewire::test(ExpiringStockList::class)
        ->assertOk();
});

test('lists only layers expiring this month by default', function (): void {
    $soon = ($this->layerExpiringIn)(10);
    ($this->layerExpiringIn)(90);

    $rows = Livewire::test(ExpiringStockList::class)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting()['data'];

    expect(array_column($rows, 'id'))->toBe([$soon->getKey()]);
});

test('a negative window is clamped to a one day minimum', function (): void {
    $tomorrow = ($this->layerExpiringIn)(1);
    ($this->layerExpiringIn)(90);

    $rows = Livewire::test(ExpiringStockList::class)
        ->set('timeFrame', TimeFrameEnum::Custom)
        ->set('days', -5)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting()['data'];

    expect(array_column($rows, 'id'))->toBe([$tomorrow->getKey()]);
});

test('widening the window brings in later layers', function (): void {
    $soon = ($this->layerExpiringIn)(10);
    $later = ($this->layerExpiringIn)(90);

    $rows = Livewire::test(ExpiringStockList::class)
        ->set('timeFrame', TimeFrameEnum::Custom)
        ->set('days', 120)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting()['data'];

    expect(array_column($rows, 'id'))
        ->toContain($soon->getKey())
        ->toContain($later->getKey());
});

test('this week lists only layers expiring before the week ends', function (): void {
    $thisWeek = ($this->layerExpiringIn)(3);
    ($this->layerExpiringIn)(7);

    $rows = Livewire::test(ExpiringStockList::class)
        ->set('timeFrame', TimeFrameEnum::ThisWeek)
        ->call('loadData')
        ->assertOk()
        ->instance()
        ->getDataForTesting()['data'];

    expect(array_column($rows, 'id'))->toBe([$thisWeek->getKey()]);
});

test('an unknown time frame falls back to this month', function (): void {
    Livewire::test(ExpiringStockList::class)
        ->set('timeFrame', TimeFrameEnum::LastYear)
        ->call('loadData')
        ->assertSet('timeFrame', TimeFrameEnum::ThisMonth);
});

test('the remaining stock is formatted as a number', function (): void {
    expect(Livewire::test(ExpiringStockList::class)->instance()->getFormatters())
        ->toHaveKey('remaining_stock', 'float');
});
