<?php

namespace FluxErp\Tests\Fixtures\Livewire\Charts;

use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\Support\Widgets\Charts\CircleChart;
use FluxErp\Traits\Livewire\Widget\MoneyChartFormattingTrait;
use FluxErp\Traits\Livewire\Widget\Widgetable;

class CircleChartFixture extends CircleChart
{
    use MoneyChartFormattingTrait, Widgetable;

    public ?array $chart = [
        'type' => 'donut',
    ];

    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public function calculateChart(): void
    {
        $this->series = [48200, 31500, 22800, 12100, 6400];
        $this->labels = ['Invoice', 'Direct Debit', 'Credit Card', 'PayPal', 'Cash'];
    }
}
