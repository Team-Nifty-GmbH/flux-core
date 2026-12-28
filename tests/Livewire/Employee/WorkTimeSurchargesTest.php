<?php

use Carbon\Carbon;
use FluxErp\Enums\SurchargeTypeEnum;
use FluxErp\Livewire\Employee\WorkTimeSurcharges;
use FluxErp\Models\Employee;
use FluxErp\Models\WorkTime;
use FluxErp\Models\WorkTimeSurchargeType;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);
});

test('renders successfully', function (): void {
    Livewire::test(WorkTimeSurcharges::class, ['employeeId' => $this->employee->getKey()])
        ->assertOk();
});

test('a month shorter than the current day shows its own surcharges', function (): void {
    $this->travelTo(Carbon::parse('2026-12-31 12:00'));

    app(WorkTimeSurchargeType::class)->create([
        'name' => 'Sunday',
        'surcharge_type_enum' => SurchargeTypeEnum::Sunday,
        'percentage' => 50,
    ]);

    foreach (['2026-11-29' => '12:00', '2026-12-06' => '11:00'] as $date => $end) {
        app(WorkTime::class)->create([
            'employee_id' => $this->employee->getKey(),
            'user_id' => $this->user->getKey(),
            'started_at' => Carbon::parse($date . ' 10:00'),
            'ended_at' => Carbon::parse($date . ' ' . $end),
            'is_daily_work_time' => true,
            'is_locked' => true,
            'is_pause' => false,
        ]);
    }

    $summary = Livewire::test(WorkTimeSurcharges::class, ['employeeId' => $this->employee->getKey()])
        ->set('month', '2026-11')
        ->instance()
        ->summary();

    expect($summary)->toHaveCount(1)
        ->and($summary[0]['hours'])->toBe('2.00');
});

test('sums the surcharge hours of the selected month per type', function (): void {
    app(WorkTimeSurchargeType::class)->create([
        'name' => 'Sunday',
        'code' => '1100',
        'surcharge_type_enum' => SurchargeTypeEnum::Sunday,
        'percentage' => 50,
        'is_tax_free' => true,
    ]);

    foreach ([['2026-11-29 10:00', '2026-11-29 12:00'], ['2026-12-06 10:00', '2026-12-06 11:30'], ['2026-12-13 10:00', '2026-12-13 11:00']] as [$start, $end]) {
        app(WorkTime::class)->create([
            'employee_id' => $this->employee->getKey(),
            'user_id' => $this->user->getKey(),
            'started_at' => Carbon::parse($start),
            'ended_at' => Carbon::parse($end),
            'is_daily_work_time' => true,
            'is_locked' => true,
            'is_pause' => false,
        ]);
    }

    $summary = Livewire::test(WorkTimeSurcharges::class, ['employeeId' => $this->employee->getKey()])
        ->set('month', '2026-12')
        ->instance()
        ->summary();

    expect($summary)->toHaveCount(1)
        ->and($summary[0]['name'])->toBe('Sunday')
        ->and($summary[0]['code'])->toBe('1100')
        ->and($summary[0]['hours'])->toBe('2.50');
});
