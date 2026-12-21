<?php

namespace FluxErp\Tests\Fixtures\Livewire\Charts;

use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\Support\Widgets\Charts\BarChart;
use FluxErp\Traits\Livewire\Widget\MoneyChartFormattingTrait;
use FluxErp\Traits\Livewire\Widget\Widgetable;

class BarChartFixture extends BarChart
{
    use MoneyChartFormattingTrait, Widgetable;

    public array $chartTypes = ['bar', 'line', 'area'];

    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public function calculateChart(): void
    {
        $this->series = [
            [
                'name' => 'Previous Period',
                'color' => 'gray-300',
                'data' => [3200, 4100, 3900, 5200, 4800, 6100],
                'hideFromTotals' => true,
            ],
            [
                'name' => 'Revenue',
                'color' => 'indigo',
                'data' => [4200, 3800, 5100, 6400, 5900, 7300],
                'growthRate' => 12.5,
            ],
        ];

        $this->xaxis = ['categories' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun']];
    }
}
