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
