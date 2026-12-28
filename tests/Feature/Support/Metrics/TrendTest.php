<?php

use Carbon\CarbonImmutable;
use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Models\Contact;
use FluxErp\Support\Metrics\Trend;

test('weekly trend buckets keep the first partial week of the last 90 days', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:30:00'));

    Contact::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create(['created_at' => '2026-09-04 12:00:00']);
    Contact::factory()
        ->hasAttached(factory: $this->dbTenant, relationship: 'tenants')
        ->create(['created_at' => '2026-12-02 09:00:00']);

    $result = Trend::make(Contact::query())
        ->setRange(TimeFrameEnum::Last90Days)
        ->count();

    expect($result->getLabels()[0])->toBe('2026-W36')
        ->and(collect($result->getLabels())->last())->toBe('2026-W49')
        ->and(array_sum($result->getData()))->toEqual(2);
});

test('the unit of a custom range gets coarser with its length', function (string $start, string $end, string $firstLabel, int $buckets): void {
    $result = Trend::make(Contact::query())
        ->setRange(TimeFrameEnum::Custom)
        ->setEndingDate(CarbonImmutable::parse($end)->endOfDay())
        ->setStartingDate(CarbonImmutable::parse($start)->startOfDay())
        ->count();

    expect($result->getLabels())->toHaveCount($buckets)
        ->and((string) $result->getLabels()[0])->toBe($firstLabel);
})->with([
    'one month' => ['2026-11-01', '2026-11-30', '2026-11-01', 30],
    'start of a month, seven weeks' => ['2026-11-01', '2026-12-20', '2026-11-01', 50],
    'start of a month, half a year' => ['2026-02-01', '2026-07-31', '2026-02', 6],
    'start of a month, two years' => ['2024-11-01', '2026-10-31', '2024-11', 24],
    'start of a month, many years' => ['2010-08-01', '2026-12-23', '2010', 17],
    'start of a quarter, one quarter' => ['2026-04-01', '2026-06-30', '2026-W14', 14],
    'start of a quarter, one year' => ['2025-07-01', '2026-06-30', '2025-W27', 53],
    'start of a quarter, many years' => ['2010-07-01', '2026-12-23', '2010', 17],
    'start of a year, one leap year' => ['2024-01-01', '2024-12-31', '2024-01', 12],
    'start of a year, two years' => ['2025-01-01', '2026-12-31', '2025-01', 24],
    'start of a year, many years' => ['2010-01-01', '2026-12-23', '2010', 17],
    'mid month, many years' => ['2010-08-17', '2026-12-23', '2010', 17],
]);
