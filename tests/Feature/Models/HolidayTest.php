<?php

use Carbon\Carbon;
use FluxErp\Actions\EmployeeDay\CloseEmployeeDay;
use FluxErp\Enums\DayPartEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Models\Employee;
use FluxErp\Models\Holiday;
use FluxErp\Models\Location;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\WorkTimeModel;

function createHoliday(array $attributes = []): Holiday
{
    return app(Holiday::class)->create(array_merge(
        [
            'name' => 'Test Holiday',
            'day_part' => DayPartEnum::FullDay,
            'is_active' => true,
        ],
        $attributes
    ));
}

function isHoliday(Carbon $date, ?int $locationId = null): bool
{
    return resolve_static(Holiday::class, 'query')
        ->isHoliday($date, $locationId)
        ->exists();
}

test('one time holiday only counts while active', function (): void {
    $date = Carbon::create(2026, 6, 15);
    $holiday = createHoliday(['date' => $date->toDateString()]);

    expect(isHoliday($date))->toBeTrue()
        ->and(isHoliday($date->copy()->addYear()))->toBeFalse();

    $holiday->update(['is_active' => false]);

    expect(isHoliday($date))->toBeFalse();
});

test('recurring holiday only counts while active', function (): void {
    $date = Carbon::create(2026, 6, 15);
    $holiday = createHoliday(['is_recurring' => true, 'month' => 6, 'day' => 15]);

    expect(isHoliday($date))->toBeTrue()
        ->and(isHoliday($date->copy()->addYear()))->toBeTrue();

    $holiday->update(['is_active' => false]);

    expect(isHoliday($date))->toBeFalse()
        ->and(isHoliday($date->copy()->addYear()))->toBeFalse();
});

test('holiday of a location only counts there and while active', function (): void {
    $date = Carbon::create(2026, 6, 15);
    [$location, $otherLocation] = collect(['Location', 'Other Location'])
        ->map(fn (string $name) => app(Location::class)->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'name' => $name,
            'is_active' => true,
        ]));

    $holiday = createHoliday(['date' => $date->toDateString()]);
    $holiday->locations()->attach($location->getKey());

    expect(isHoliday($date, $location->getKey()))->toBeTrue()
        ->and(isHoliday($date, $otherLocation->getKey()))->toBeFalse()
        ->and(isHoliday($date))->toBeFalse();

    $holiday->update(['is_active' => false]);

    expect(isHoliday($date, $location->getKey()))->toBeFalse();
});

test('inactive holiday does not hide an active one on the same day', function (): void {
    $date = Carbon::create(2026, 6, 15);
    createHoliday(['date' => $date->toDateString(), 'is_active' => false]);
    $active = createHoliday(['date' => $date->toDateString()]);

    expect(
        resolve_static(Holiday::class, 'query')
            ->isHoliday($date)
            ->pluck('id')
            ->all()
    )
        ->toBe([$active->getKey()]);
});

test('closing a day ignores an inactive holiday', function (string $dayPart): void {
    $date = Carbon::now()->previous(Carbon::MONDAY);

    $workTimeModel = app(WorkTimeModel::class)->create([
        'name' => 'Standard 40h',
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 30,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff,
        'is_active' => true,
    ]);
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'employment_date' => $date->copy()->subYear(),
        'is_active' => true,
    ]);
    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $employee->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
        'valid_from' => $date->copy()->subYear(),
        'annual_vacation_days' => 30,
    ]);

    createHoliday([
        'date' => $date->toDateString(),
        'day_part' => $dayPart,
        'is_active' => false,
    ]);

    $employeeDay = CloseEmployeeDay::make([
        'employee_id' => $employee->getKey(),
        'date' => $date,
    ])
        ->validate()
        ->execute();

    expect($employeeDay->holiday_id)->toBeNull()
        ->and($employeeDay->is_holiday)->toBeFalse()
        ->and($employeeDay->is_work_day)->toBeTrue()
        ->and($employeeDay->target_hours)->toEqual(8);
})->with([
    'full day' => DayPartEnum::FullDay,
    'half day' => DayPartEnum::SecondHalf,
]);
