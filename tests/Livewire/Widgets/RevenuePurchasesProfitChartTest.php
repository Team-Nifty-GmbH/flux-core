<?php

use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Livewire\Widgets\RevenuePurchasesProfitChart;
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
