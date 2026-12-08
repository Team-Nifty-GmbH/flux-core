<?php

namespace FluxErp\Tests\Fixtures\Livewire\Charts;

use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\Support\Widgets\Charts\RadialBarChart;
use FluxErp\Traits\Livewire\Widget\Widgetable;

class RadialBarChartFixture extends RadialBarChart
{
    use Widgetable;

    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public function calculateChart(): void
    {
        $this->max = 100;
        $this->series = [72, 45];
        $this->labels = ['Revenue Target', 'New Customers'];
    }
}
