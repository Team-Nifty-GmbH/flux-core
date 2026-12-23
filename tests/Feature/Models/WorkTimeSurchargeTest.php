<?php

use Carbon\Carbon;
use FluxErp\Actions\Employee\CreateEmployee;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Actions\WorkTimeSurchargeType\UpdateWorkTimeSurchargeType;
use FluxErp\Enums\SurchargeTypeEnum;
use FluxErp\Models\Holiday;
use FluxErp\Models\Location;
use FluxErp\Models\WorkTime;
use FluxErp\Models\WorkTimeSurcharge;
use FluxErp\Models\WorkTimeSurchargeType;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $workTimeModel = CreateWorkTimeModel::make([
        'name' => 'Standard',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
        'is_active' => true,
    ])->validate()->execute();

    $this->employee = CreateEmployee::make([
        'firstname' => 'John',
        'lastname' => 'Doe',
        'employment_date' => '2026-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
    ])->validate()->execute();

    $this->surchargeType = fn (array $attributes): WorkTimeSurchargeType => app(WorkTimeSurchargeType::class)
        ->create(array_merge(['name' => 'Surcharge', 'percentage' => 25], $attributes));

    $this->workTime = fn (string $start, string $end, array $attributes = []): WorkTime => app(WorkTime::class)
        ->create(array_merge([
            'employee_id' => $this->employee->getKey(),
            'user_id' => $this->user->getKey(),
            'started_at' => Carbon::parse($start),
            'ended_at' => Carbon::parse($end),
            'is_daily_work_time' => true,
            'is_locked' => true,
            'is_pause' => false,
        ], $attributes));

    $this->minutes = fn (WorkTime $workTime): array => $workTime->workTimeSurcharges()
        ->orderBy('date')
        ->get()
        ->map(fn (WorkTimeSurcharge $surcharge) => [
            $surcharge->workTimeSurchargeType->name,
            $surcharge->date->toDateString(),
            $surcharge->minutes,
        ])
        ->all();
});

test('night work over midnight is split by window and the higher rate wins', function (): void {
    ($this->surchargeType)([
        'name' => 'Night',
        'surcharge_type_enum' => SurchargeTypeEnum::Night,
        'percentage' => 25,
        'time_from' => '20:00',
        'time_to' => '06:00',
    ]);
    ($this->surchargeType)([
        'name' => 'Deep night',
        'surcharge_type_enum' => SurchargeTypeEnum::Night,
        'percentage' => 40,
        'time_from' => '00:00',
        'time_to' => '04:00',
    ]);

    // Friday 18:00 until Saturday 05:00
    $workTime = ($this->workTime)('2026-12-04 18:00', '2026-12-05 05:00');

    // All of it counts for the employee day the shift started on
    expect(($this->minutes)($workTime))->toEqualCanonicalizing([
        ['Night', '2026-12-04', 300],
        ['Deep night', '2026-12-04', 240],
    ]);
});

test('sunday and night surcharges add up', function (): void {
    ($this->surchargeType)([
        'name' => 'Sunday',
        'surcharge_type_enum' => SurchargeTypeEnum::Sunday,
        'percentage' => 50,
    ]);
    ($this->surchargeType)([
        'name' => 'Night',
        'surcharge_type_enum' => SurchargeTypeEnum::Night,
        'percentage' => 25,
        'time_from' => '20:00',
        'time_to' => '06:00',
    ]);

    $workTime = ($this->workTime)('2026-12-06 19:00', '2026-12-06 22:00');

    expect(($this->minutes)($workTime))->toEqualCanonicalizing([
        ['Sunday', '2026-12-06', 180],
        ['Night', '2026-12-06', 120],
    ]);
});

test('a holiday replaces the lower sunday rate', function (): void {
    ($this->surchargeType)([
        'name' => 'Sunday',
        'surcharge_type_enum' => SurchargeTypeEnum::Sunday,
        'percentage' => 50,
    ]);
    ($this->surchargeType)([
        'name' => 'Holiday',
        'surcharge_type_enum' => SurchargeTypeEnum::Holiday,
        'percentage' => 125,
    ]);
    app(Holiday::class)->create([
        'name' => 'Public holiday',
        'date' => '2026-12-06',
        'day_part' => 'full_day',
        'is_active' => true,
    ]);

    $workTime = ($this->workTime)('2026-12-06 10:00', '2026-12-06 12:00');

    expect(($this->minutes)($workTime))->toBe([['Holiday', '2026-12-06', 120]]);
});

test('only holidays of the employee location give a holiday surcharge', function (): void {
    ($this->surchargeType)([
        'name' => 'Holiday',
        'surcharge_type_enum' => SurchargeTypeEnum::Holiday,
        'percentage' => 125,
    ]);
    $ownLocation = app(Location::class)->create(['name' => 'Own location']);
    $otherLocation = app(Location::class)->create(['name' => 'Other location']);
    $this->employee->update(['location_id' => $ownLocation->getKey()]);

    app(Holiday::class)
        ->create(['name' => 'Own holiday', 'date' => '2026-12-08', 'day_part' => 'full_day'])
        ->locations()
        ->attach($ownLocation);
    app(Holiday::class)
        ->create(['name' => 'Other holiday', 'date' => '2026-12-09', 'day_part' => 'full_day'])
        ->locations()
        ->attach($otherLocation);

    expect(($this->minutes)(($this->workTime)('2026-12-08 10:00', '2026-12-08 12:00')))
        ->toBe([['Holiday', '2026-12-08', 120]])
        ->and(($this->minutes)(($this->workTime)('2026-12-09 10:00', '2026-12-09 12:00')))
        ->toBe([]);
});

test('a fixed date surcharge only counts inside its time window', function (): void {
    ($this->surchargeType)([
        'name' => 'Christmas Eve',
        'surcharge_type_enum' => SurchargeTypeEnum::Date,
        'percentage' => 150,
        'month' => 12,
        'day' => 24,
        'time_from' => '14:00',
        'time_to' => '00:00',
    ]);

    $workTime = ($this->workTime)('2026-12-24 12:00', '2026-12-24 16:30');

    expect(($this->minutes)($workTime))->toBe([['Christmas Eve', '2026-12-24', 150]]);
});

test('pauses inside the work time are not surcharged', function (): void {
    ($this->surchargeType)([
        'name' => 'Night',
        'surcharge_type_enum' => SurchargeTypeEnum::Night,
        'time_from' => '20:00',
        'time_to' => '06:00',
    ]);

    $workTime = ($this->workTime)('2026-12-03 20:00', '2026-12-03 23:00');
    ($this->workTime)('2026-12-03 21:00', '2026-12-03 21:30', [
        'parent_id' => $workTime->getKey(),
        'is_pause' => true,
    ]);

    expect(($this->minutes)($workTime))->toBe([['Night', '2026-12-03', 150]]);
});

test('paused time of the work time reduces the surcharged minutes', function (): void {
    ($this->surchargeType)([
        'name' => 'Night',
        'surcharge_type_enum' => SurchargeTypeEnum::Night,
        'time_from' => '22:00',
        'time_to' => '06:00',
    ]);

    $workTime = ($this->workTime)('2026-12-03 22:00', '2026-12-04 06:00', ['paused_time_ms' => 45 * 60000]);

    expect(($this->minutes)($workTime))->toBe([['Night', '2026-12-03', 435]]);
});

test('surcharges keep rate and tax free flag of the type at calculation time', function (): void {
    $type = ($this->surchargeType)([
        'name' => 'Sunday',
        'code' => '1100',
        'surcharge_type_enum' => SurchargeTypeEnum::Sunday,
        'percentage' => 50,
        'is_tax_free' => true,
    ]);

    $workTime = ($this->workTime)('2026-12-06 10:00', '2026-12-06 11:00');
    $type->update(['percentage' => 60, 'is_tax_free' => false]);

    $surcharge = $workTime->workTimeSurcharges()->sole();

    expect($surcharge->employee_id)->toBe($this->employee->getKey())
        ->and(bccomp($surcharge->percentage, 50))->toBe(0)
        ->and($surcharge->is_tax_free)->toBeTrue();
});

test('surcharges of a deleted type keep its name', function (): void {
    $type = ($this->surchargeType)(['name' => 'Sunday', 'surcharge_type_enum' => SurchargeTypeEnum::Sunday]);
    $workTime = ($this->workTime)('2026-12-06 10:00', '2026-12-06 11:00');

    $type->delete();

    expect(($this->minutes)($workTime))->toBe([['Sunday', '2026-12-06', 60]]);
});

test('inactive types, open and unlocked work times get no surcharges', function (): void {
    ($this->surchargeType)([
        'name' => 'Sunday',
        'surcharge_type_enum' => SurchargeTypeEnum::Sunday,
        'is_active' => false,
    ]);

    expect(($this->minutes)(($this->workTime)('2026-12-06 10:00', '2026-12-06 11:00')))->toBe([]);

    ($this->surchargeType)(['name' => 'Active', 'surcharge_type_enum' => SurchargeTypeEnum::Sunday]);

    expect(($this->minutes)(($this->workTime)('2026-12-13 10:00', '2026-12-13 11:00', ['is_locked' => false])))
        ->toBe([])
        ->and(($this->minutes)(($this->workTime)('2026-12-13 12:00', '2026-12-13 13:00')))
        ->toBe([['Active', '2026-12-13', 60]]);
});

test('changing and deleting a work time recalculates its surcharges', function (): void {
    ($this->surchargeType)(['name' => 'Sunday', 'surcharge_type_enum' => SurchargeTypeEnum::Sunday]);

    $workTime = ($this->workTime)('2026-12-06 10:00', '2026-12-06 11:00');
    $workTime->update(['ended_at' => Carbon::parse('2026-12-06 12:00')]);

    expect(($this->minutes)($workTime))->toBe([['Sunday', '2026-12-06', 120]]);

    $workTime->delete();

    expect(WorkTimeSurcharge::query()->where('work_time_id', $workTime->getKey())->exists())->toBeFalse();
});

describe('in the display timezone', function (): void {
    beforeEach(function (): void {
        config(['flux.display_timezone' => 'Europe/Berlin']);

        $this->localWorkTime = fn (string $start, string $end): WorkTime => ($this->workTime)(
            Carbon::parse($start, 'Europe/Berlin')->utc()->toDateTimeString(),
            Carbon::parse($end, 'Europe/Berlin')->utc()->toDateTimeString()
        );

        $this->nightType = fn () => ($this->surchargeType)([
            'name' => 'Night',
            'surcharge_type_enum' => SurchargeTypeEnum::Night,
            'time_from' => '22:00',
            'time_to' => '06:00',
        ]);
    });

    test('a night shift is surcharged by local time', function (string $start, string $end, int $minutes): void {
        ($this->nightType)();

        $workTime = ($this->localWorkTime)($start, $end);

        expect(($this->minutes)($workTime))->toBe([['Night', substr($start, 0, 10), $minutes]]);
    })->with([
        'winter' => ['2026-12-04 20:00', '2026-12-05 03:00', 300],
        'summer' => ['2026-07-03 20:00', '2026-07-04 03:00', 300],
        'end of summer time' => ['2026-10-24 20:00', '2026-10-25 03:00', 360],
    ]);

    test('sunday ends at local midnight and the shift counts for its start day', function (): void {
        ($this->surchargeType)([
            'name' => 'Sunday',
            'surcharge_type_enum' => SurchargeTypeEnum::Sunday,
            'percentage' => 50,
        ]);
        ($this->nightType)();

        $workTime = ($this->localWorkTime)('2026-12-06 23:00', '2026-12-07 01:00');

        expect(($this->minutes)($workTime))->toEqualCanonicalizing([
            ['Sunday', '2026-12-06', 60],
            ['Night', '2026-12-06', 120],
        ]);
    });

    test('a holiday is matched on its local date', function (): void {
        ($this->surchargeType)([
            'name' => 'Holiday',
            'surcharge_type_enum' => SurchargeTypeEnum::Holiday,
            'percentage' => 125,
        ]);
        app(Holiday::class)->create([
            'name' => 'Public holiday',
            'date' => '2026-12-25',
            'day_part' => 'full_day',
            'is_active' => true,
        ]);

        $workTime = ($this->localWorkTime)('2026-12-25 00:30', '2026-12-25 06:00');

        expect(($this->minutes)($workTime))->toBe([['Holiday', '2026-12-25', 330]]);
    });

    test('a work time starting after local midnight is dated on its employee day', function (): void {
        ($this->nightType)();

        $workTime = ($this->localWorkTime)('2026-12-08 00:30', '2026-12-08 08:00');

        expect($workTime->employeeDayDate($workTime->started_at))->toBe('2026-12-08')
            ->and(($this->minutes)($workTime))->toBe([['Night', '2026-12-08', 330]]);
    });
});

test('a partial update cannot leave half a time window', function (array $data): void {
    $type = ($this->surchargeType)([
        'name' => 'Night',
        'surcharge_type_enum' => SurchargeTypeEnum::Night,
        'time_from' => '22:00',
        'time_to' => '06:00',
    ]);

    expect(fn () => UpdateWorkTimeSurchargeType::make(array_merge(['id' => $type->getKey()], $data))
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class)
        ->and($type->refresh()->time_from)->toStartWith('22:00');
})->with([
    'start removed' => [['time_from' => null]],
    'end removed' => [['time_to' => null]],
    'both removed from a night type' => [['time_from' => null, 'time_to' => null]],
]);

test('a partial update may change one end of a time window', function (): void {
    $type = ($this->surchargeType)([
        'name' => 'Night',
        'surcharge_type_enum' => SurchargeTypeEnum::Night,
        'time_from' => '22:00',
        'time_to' => '06:00',
    ]);

    UpdateWorkTimeSurchargeType::make(['id' => $type->getKey(), 'time_from' => '20:00'])
        ->validate()
        ->execute();

    expect($type->refresh()->time_from)->toStartWith('20:00')
        ->and($type->time_to)->toStartWith('06:00');
});

test('a partial update cannot leave half a fixed date', function (array $data): void {
    $type = ($this->surchargeType)([
        'name' => 'Christmas',
        'surcharge_type_enum' => SurchargeTypeEnum::Date,
        'month' => 12,
        'day' => 25,
    ]);

    expect(fn () => UpdateWorkTimeSurchargeType::make(array_merge(['id' => $type->getKey()], $data))
        ->validate()
        ->execute()
    )->toThrow(ValidationException::class)
        ->and($type->refresh()->month)->toBe(12)
        ->and($type->day)->toBe(25);
})->with([
    'month removed' => [['month' => null]],
    'day removed' => [['day' => null]],
]);
