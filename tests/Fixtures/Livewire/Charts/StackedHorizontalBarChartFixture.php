<?php

namespace FluxErp\Tests\Fixtures\Livewire\Charts;

use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\Support\Widgets\Charts\BarChart;
use FluxErp\Traits\Livewire\Widget\Widgetable;

class StackedHorizontalBarChartFixture extends BarChart
{
    use Widgetable;

    public ?array $chart = [
        'type' => 'bar',
        'stacked' => true,
    ];

    public ?array $dataLabels = [
        'enabled' => true,
    ];

    public ?array $plotOptions = [
        'bar' => [
            'horizontal' => true,
        ],
    ];

    public bool $showTotals = false;

    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public function calculateChart(): void
    {
        $this->series = [
            ['name' => 'Open', 'color' => 'amber', 'data' => [5, 3, 8, 2]],
            ['name' => 'In Progress', 'color' => 'sky', 'data' => [2, 6, 1, 4]],
            ['name' => 'Done', 'color' => 'emerald', 'data' => [9, 4, 6, 7]],
        ];

        $this->xaxis = ['categories' => ['Anna', 'Ben', 'Clara', 'David']];
    }
}
