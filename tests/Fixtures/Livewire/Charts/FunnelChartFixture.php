<?php

namespace FluxErp\Tests\Fixtures\Livewire\Charts;

use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\Support\Widgets\Charts\FunnelChart;

class FunnelChartFixture extends FunnelChart
{
    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public function calculateChart(): void
    {
        $this->series = [
            ['name' => 'Leads', 'data' => [420, 260, 140, 80, 35]],
        ];

        $this->xaxis = ['categories' => ['Contacted', 'Qualified', 'Offer', 'Negotiation', 'Won']];
    }
}
