<?php

namespace FluxErp\Tests\Fixtures\Livewire\Charts;

use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\Support\Widgets\Charts\TreemapChart;

class TreemapChartFixture extends TreemapChart
{
    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public function calculateChart(): void
    {
        $this->series = [
            [
                'data' => [
                    ['x' => 'Software', 'y' => 218],
                    ['x' => 'Hardware', 'y' => 149],
                    ['x' => 'Services', 'y' => 184],
                    ['x' => 'Support', 'y' => 55],
                    ['x' => 'Training', 'y' => 84],
                    ['x' => 'Licenses', 'y' => 31],
                ],
            ],
        ];

        $this->xaxis = ['categories' => ['Software', 'Hardware', 'Services', 'Support', 'Training', 'Licenses']];
    }
}
