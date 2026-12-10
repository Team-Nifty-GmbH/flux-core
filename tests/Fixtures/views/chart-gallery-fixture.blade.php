<div class="grid grid-cols-2 gap-4 p-4">
    @foreach ([
        \FluxErp\Tests\Fixtures\Livewire\Charts\BarChartFixture::class,
        \FluxErp\Tests\Fixtures\Livewire\Charts\LineChartFixture::class,
        \FluxErp\Tests\Fixtures\Livewire\Charts\StackedHorizontalBarChartFixture::class,
        \FluxErp\Tests\Fixtures\Livewire\Charts\CircleChartFixture::class,
        \FluxErp\Tests\Fixtures\Livewire\Charts\RadialBarChartFixture::class,
        \FluxErp\Tests\Fixtures\Livewire\Charts\TimelineChartFixture::class,
        \FluxErp\Tests\Fixtures\Livewire\Charts\FunnelChartFixture::class,
        \FluxErp\Tests\Fixtures\Livewire\Charts\TreemapChartFixture::class,
    ] as $chart)
        <div
            class="dark:bg-dark-700 h-96 rounded-lg bg-white shadow"
            data-chart-fixture="{{ class_basename($chart) }}"
        >
            @livewire($chart, ['lazy' => true], key($chart))
        </div>
    @endforeach
</div>
