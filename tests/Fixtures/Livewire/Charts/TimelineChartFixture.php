<?php

namespace FluxErp\Tests\Fixtures\Livewire\Charts;

use FluxErp\Enums\ChartColorEnum;
use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\Support\Widgets\Charts\TimelineChart;
use FluxErp\Traits\Livewire\Widget\Widgetable;
use Illuminate\Support\Carbon;

class TimelineChartFixture extends TimelineChart
{
    use Widgetable;

    public ?array $plotOptions = [
        'bar' => [
            'horizontal' => true,
            'rangeBarGroupRows' => true,
        ],
    ];

    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public function calculateChart(): void
    {
        $ranges = [
            'Order #1001' => ['2026-12-01', '2026-12-04'],
            'Order #1002' => ['2026-12-03', '2026-12-10'],
            'Order #1003' => ['2026-12-08', '2026-12-09'],
            'Order #1004' => ['2026-12-11', '2026-12-18'],
        ];

        $this->series = [
            [
                'data' => array_map(
                    fn (string $label, array $range): array => [
                        'x' => $label,
                        'y' => [
                            Carbon::parse($range[0])->timestamp * 1000,
                            Carbon::parse($range[1])->timestamp * 1000,
                        ],
                        'fillColor' => ChartColorEnum::Blue,
                    ],
                    array_keys($ranges),
                    $ranges
                ),
            ],
        ];

        $this->xaxis = ['type' => 'datetime'];
    }
}
