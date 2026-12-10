<?php

use FluxErp\Tests\Fixtures\Livewire\Charts\ChartGalleryFixture;

function chartGallery(): mixed
{
    $page = visitLivewire(ChartGalleryFixture::class)->resize(1400, 1900);

    $page->script(<<<'JS'
        () => new Promise((resolve, reject) => {
            const timeout = setTimeout(() => reject(new Error('Charts did not render')), 15000);
            const check = () => {
                const charts = Array.from(document.querySelectorAll('[apex_chart]'))
                    .map((el) => Alpine.$data(el).chart?.instance);

                if (charts.length === 8 && charts.every((chart) => chart?.getDatasetMeta(0)?.data?.length)) {
                    clearTimeout(timeout);
                    setTimeout(resolve, 600);
                } else {
                    setTimeout(check, 200);
                }
            };
            check();
        })
    JS);

    return $page;
}

function chartScript(string $fixture, string $body): string
{
    return <<<JS
        (() => {
            const component = Alpine.\$data(document.querySelector('[data-chart-fixture="{$fixture}"] [apex_chart]'));
            const chart = component.chart?.instance;
            {$body}
        })()
    JS;
}

test('every apex chart type renders as a chart.js chart', function (): void {
    $page = chartGallery()->assertNoJavaScriptErrors();

    $expected = [
        'BarChartFixture' => ['bar', 'bar,bar'],
        'LineChartFixture' => ['bar', 'line,line'],
        'StackedHorizontalBarChartFixture' => ['bar', 'bar,bar,bar'],
        'CircleChartFixture' => ['doughnut', 'doughnut'],
        'RadialBarChartFixture' => ['doughnut', 'doughnut,doughnut'],
        'TimelineChartFixture' => ['bar', 'bar'],
        'FunnelChartFixture' => ['bar', 'bar'],
        'TreemapChartFixture' => ['treemap', 'treemap'],
    ];

    foreach ($expected as $fixture => [$type, $datasetTypes]) {
        expect($page->script(chartScript($fixture, <<<'JS'
            return [
                chart.config.type,
                chart.data.datasets.map((d, i) => chart.getDatasetMeta(i).type).join(','),
                chart.getDatasetMeta(0).data.length > 0,
            ];
        JS)))->toBe([$type, $datasetTypes, true], $fixture);
    }

    $page->screenshot(fullPage: true, filename: 'charts-light');
    $page->script("() => document.body.classList.add('dark')");
    $page->wait(1);
    $page->screenshot(fullPage: true, filename: 'charts-dark');
});

test('horizontal and stacked bar options map to chart.js scales', function (): void {
    $page = chartGallery();

    expect($page->script(chartScript('StackedHorizontalBarChartFixture', <<<'JS'
        return [chart.options.indexAxis, chart.options.scales.x.stacked, chart.options.scales.y.stacked];
    JS)))->toBe(['y', true, true]);
});

test('php js formatters receive apex style opts', function (): void {
    $page = chartGallery();

    expect($page->script(chartScript('FunnelChartFixture', <<<'JS'
        return chart.config.options.plugins.apexDataLabels.format(0, 0);
    JS)))->toBe('Contacted: 420')
        ->and($page->script(chartScript('TreemapChartFixture', <<<'JS'
            return chart.data.datasets[0].labels.formatter({ raw: { _data: chart.data.datasets[0].data[0] } });
        JS)))->toBe('Software: Software')
        ->and($page->script(chartScript('CircleChartFixture', <<<'JS'
            return chart.config.options.plugins.apexCenterLabel.content(null);
        JS)))->toBe(['Total', '$121,000.00'])
        ->and($page->script(chartScript('BarChartFixture', <<<'JS'
            return chart.scales.y.ticks.map((tick) => tick.label).at(-1);
        JS)))->toBe('$8,000.00')
        ->and($page->script(chartScript('LineChartFixture', <<<'JS'
            return chart.scales.x.ticks.map((tick) => tick.label)[0];
        JS)))->toBe('Jun 26');
});

test('timeline ranges land on a date axis', function (): void {
    $page = chartGallery();

    expect($page->script(chartScript('TimelineChartFixture', <<<'JS'
        return [
            chart.scales.x.type,
            new Date(chart.scales.x.min).getUTCFullYear(),
            chart.scales.y.getLabels(),
        ];
    JS)))->toBe(['time', 2026, ['Order #1001', 'Order #1002', 'Order #1003', 'Order #1004']]);
});

test('legend click hides the series and dispatches apex legend click', function (): void {
    $page = chartGallery();

    $page->script(<<<'JS'
        () => {
            window.legendEvents = [];
            document.addEventListener('apex-legend-click', (event) => window.legendEvents.push(event.detail.payload));
        }
    JS);

    $page->script(chartScript('LineChartFixture', <<<'JS'
        const box = chart.legend.legendHitBoxes[1];
        const rect = chart.canvas.getBoundingClientRect();
        const init = {
            bubbles: true,
            clientX: rect.left + box.left + box.width / 2,
            clientY: rect.top + box.top + box.height / 2,
        };
        chart.canvas.dispatchEvent(new MouseEvent('click', init));
    JS));

    expect($page->script(<<<'JS'
        async () => {
            for (let i = 0; i < 20 && window.legendEvents.length === 0; i++) {
                await new Promise((resolve) => setTimeout(resolve, 50));
            }

            return window.legendEvents.map(({ seriesIndex, seriesName, isHidden }) => [seriesIndex, seriesName, isHidden]);
        }
    JS))
        ->toBe([[1, 'Offers', false]])
        ->and($page->script(chartScript('LineChartFixture', 'return chart.isDatasetVisible(1);')))
        ->toBeFalse();
});

test('dark mode restyles the chart', function (): void {
    $page = chartGallery();
    $light = $page->script(chartScript('BarChartFixture', 'return chart.options.scales.x.ticks.color;'));

    $page->script("() => document.body.classList.add('dark')");
    $page->wait(0.5);

    expect($page->script(chartScript('BarChartFixture', 'return chart.options.scales.x.ticks.color;')))
        ->not->toBe($light);
});

test('switching the chart type rebuilds the chart', function (): void {
    $page = chartGallery();

    $page->script(chartScript('BarChartFixture', "component.chartType = 'area';"));
    $page->wait(0.5);

    expect($page->script(chartScript('BarChartFixture', <<<'JS'
        return chart.data.datasets.map((d, i) => [chart.getDatasetMeta(i).type, d.fill]);
    JS)))->toBe([['line', 'origin'], ['line', 'origin']]);
});

test('direct apex charts calls render through the chart.js adapter', function (): void {
    $page = chartGallery();

    expect($page->script(<<<'JS'
        (async () => {
            const make = async (options) => {
                const el = document.createElement('div');
                document.body.appendChild(el);
                const chart = new window.ApexCharts(el, options);
                await chart.render();

                return chart;
            };

            const area = await make({
                chart: { type: 'area', height: 180, toolbar: { show: false } },
                series: [{ name: 'Balance', data: [[Date.UTC(2026, 10, 1), 1200], [Date.UTC(2026, 10, 15), 900]] }],
                xaxis: { type: 'datetime' },
                tooltip: { x: { format: 'dd.MM.yyyy' } },
            });
            const mixed = await make({
                chart: { type: 'bar', height: 300 },
                series: [{ name: 'Amount', type: 'bar', data: [3, 5, 4] }, { name: 'Trend', type: 'line', data: [3, 4, 5] }],
                stroke: { width: [0, 3] },
                xaxis: { categories: ['Jan', 'Feb', 'Mar'] },
                annotations: { xaxis: [{ x: 'Feb', x2: 'Mar', fillColor: '#f59e0b', opacity: 0.1, label: { text: 'Update' } }] },
            });
            const radial = await make({
                chart: { type: 'radialBar', height: 200 },
                series: [64],
                labels: ['Progress'],
                plotOptions: { radialBar: { dataLabels: { value: { formatter: (val) => val + '%' } } } },
            });

            await radial.updateSeries([80]);

            return [
                area.instance.scales.x.type,
                area.instance.getDatasetMeta(0).type,
                area.instance.data.datasets[0].fill,
                area.el.firstChild.style.height,
                mixed.instance.data.datasets.map((d, i) => mixed.instance.getDatasetMeta(i).type),
                mixed.instance.data.datasets[1].borderWidth,
                radial.instance.data.datasets[0].data,
                radial.instance.config.options.plugins.apexCenterLabel.content(null),
            ];
        })()
    JS))->toBe([
        'time',
        'line',
        'origin',
        '180px',
        ['bar', 'line'],
        3,
        [80, 20],
        ['Progress', '80%'],
    ]);
});

test('apex charts edge cases render through the chart.js adapter', function (): void {
    $page = chartGallery();

    expect($page->script(<<<'JS'
        (async () => {
            const make = async (options) => {
                const el = document.createElement('div');
                el.style.width = '600px';
                document.body.appendChild(el);
                const chart = new window.ApexCharts(el, options);
                await chart.render();

                return chart;
            };
            const settle = () => new Promise((resolve) => setTimeout(resolve, 1200));

            const withoutCategories = await make({
                chart: { type: 'bar', height: 240 },
                series: [{ name: 'Anna', data: [5] }, { name: 'Ben', data: [3] }],
            });

            const detached = await make({
                chart: { type: 'line', height: 240 },
                series: [{ name: 'Revenue', data: [1, 2] }],
                xaxis: { categories: ['Jan', 'Feb'] },
            });
            detached.el.replaceChildren();
            await detached.updateOptions({ series: [{ name: 'Revenue', data: [2, 3] }] });

            const timeline = await make({
                chart: { type: 'rangeBar', height: 240 },
                series: [{ name: 'Orders', data: [{ x: 'Order #1', y: [Date.UTC(2026, 0, 1), Date.UTC(2026, 0, 20)] }] }],
                xaxis: { type: 'datetime' },
                yaxis: { labels: { formatter: (val) => 'Row ' + val } },
            });

            const selections = [];
            const grouped = await make({
                chart: {
                    type: 'bar',
                    height: 300,
                    events: {
                        dataPointSelection: (event, context, config) => selections.push(['point', config.seriesIndex, config.dataPointIndex]),
                        markerClick: (event, context, config) => selections.push(['marker', config.seriesIndex, config.dataPointIndex]),
                    },
                },
                series: [{ name: 'A', data: [3, 5] }, { name: 'B', type: 'line', data: [4, 6] }],
                xaxis: { categories: ['x', 'y'] },
            });

            await settle();

            const click = async (chart, x, y) => {
                const rect = chart.canvas.getBoundingClientRect();
                chart.canvas.dispatchEvent(new MouseEvent('click', { bubbles: true, clientX: rect.left + x, clientY: rect.top + y }));
                await new Promise((resolve) => setTimeout(resolve, 100));
            };
            const bar = grouped.instance.getDatasetMeta(0).data[1];
            await click(grouped.instance, bar.x, (bar.y + bar.base) / 2);
            const marker = grouped.instance.getDatasetMeta(1).data[1];
            await click(grouped.instance, marker.x, marker.y);
            const area = grouped.instance.chartArea;
            await click(grouped.instance, area.left + 2, area.bottom - 2);

            const firstBar = withoutCategories.instance.getDatasetMeta(1).data[0];

            return [
                Number.isFinite(firstBar.x) && Number.isFinite(firstBar.y),
                withoutCategories.instance.scales.x.getLabels(),
                detached.el.querySelector('canvas') !== null,
                detached.instance.canvas.isConnected,
                timeline.instance.scales.y.ticks.map((tick) => tick.label),
                selections,
            ];
        })()
    JS))->toBe([
        true,
        [1],
        true,
        true,
        ['Row Order #1'],
        [['point', 0, 1], ['point', 1, 1], ['marker', 1, 1]],
    ]);
});

test('chart.js is available globally with the treemap and time scale registered', function (): void {
    $page = chartGallery();

    expect($page->script(<<<'JS'
        () => {
            const canvas = document.createElement('canvas');
            document.body.appendChild(canvas);
            const chart = new window.Chart(canvas, {
                type: 'treemap',
                data: { datasets: [{ data: [3, 2, 1] }] },
                options: { animation: false, scales: {} },
            });
            const time = new window.Chart(document.body.appendChild(document.createElement('canvas')), {
                type: 'line',
                data: { datasets: [{ data: [{ x: Date.UTC(2026, 0, 1), y: 1 }, { x: Date.UTC(2026, 0, 5), y: 2 }] }] },
                options: { animation: false, scales: { x: { type: 'time' } } },
            });

            return [chart.getDatasetMeta(0).type, time.scales.x.type];
        }
    JS))->toBe(['treemap', 'time']);
});

test('native chart.js charts use the app font and theme neutral colors', function (): void {
    $page = chartGallery();

    expect($page->script(<<<'JS'
        () => {
            const chart = new window.Chart(document.body.appendChild(document.createElement('canvas')), {
                type: 'bar',
                data: { labels: ['a'], datasets: [{ data: [1] }] },
                options: { animation: false },
            });

            return [
                chart.scales.x._resolveTickFontOptions(0).family === getComputedStyle(document.body).fontFamily,
                chart.scales.x.options.ticks.color,
                chart.scales.y.options.grid.color,
            ];
        }
    JS))->toBe([true, '#9ca3af', 'rgba(156, 163, 175, 0.25)']);
});
