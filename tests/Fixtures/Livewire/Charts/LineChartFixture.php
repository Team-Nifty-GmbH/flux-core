<?php

namespace FluxErp\Tests\Fixtures\Livewire\Charts;

use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\Support\Widgets\Charts\LineChart;
use FluxErp\Traits\Livewire\Widget\HasTemporalXAxisFormatter;
use FluxErp\Traits\Livewire\Widget\Widgetable;

class LineChartFixture extends LineChart
{
    use HasTemporalXAxisFormatter, Widgetable;

    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public function calculateChart(): void
    {
        $this->series = [
            ['name' => 'Orders', 'color' => 'emerald', 'data' => [12, 19, 15, 22, 28, 24, 31]],
            ['name' => 'Offers', 'color' => 'violet', 'data' => [20, 18, 25, 21, 30, 35, 33]],
        ];

        $this->xaxis = [
            'categories' => ['2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'],
        ];
    }
}
