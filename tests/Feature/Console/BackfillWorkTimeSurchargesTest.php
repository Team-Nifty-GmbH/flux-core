<?php

use Carbon\Carbon;
use FluxErp\Actions\Employee\CreateEmployee;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Enums\SurchargeTypeEnum;
use FluxErp\Models\PayrollRun;
use FluxErp\Models\WorkTime;
use FluxErp\Models\WorkTimeSurcharge;
use FluxErp\Models\WorkTimeSurchargeType;

beforeEach(function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);
    $this->travelTo(Carbon::parse('2026-07-06 10:00:00'));

    $workTimeModel = CreateWorkTimeModel::make([
        'name' => 'Standard',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
        'is_active' => true,
    ])
        ->validate()
        ->execute();

    $this->employee = CreateEmployee::make([
        'firstname' => 'John',
        'lastname' => 'Doe',
        'employment_date' => '2026-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
    ])
        ->validate()
        ->execute();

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

    $this->sunday = fn (int $percentage = 50): WorkTimeSurchargeType => app(WorkTimeSurchargeType::class)->create([
        'name' => 'Sunday',
        'surcharge_type_enum' => SurchargeTypeEnum::Sunday,
        'percentage' => $percentage,
    ]);
});

test('the preview shows the surcharges without storing them', function (): void {
    ($this->workTime)('2026-06-14 08:00:00', '2026-06-14 12:00:00');
    ($this->sunday)();

    $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-06'])
        ->expectsOutputToContain('Sunday')
        ->expectsOutputToContain('240')
        ->assertSuccessful();

    expect(WorkTimeSurcharge::query()->count())->toBe(0);
});

test('force stores the surcharges of the given month only', function (): void {
    $june = ($this->workTime)('2026-06-14 08:00:00', '2026-06-14 12:00:00');
    ($this->workTime)('2026-07-05 08:00:00', '2026-07-05 12:00:00');
    ($this->sunday)();

    $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-06', '--force' => true])
        ->assertSuccessful();

    expect(WorkTimeSurcharge::query()->sole())
        ->work_time_id->toBe($june->getKey())
        ->minutes->toBe(240);
});

test('the month is the one of the display timezone', function (): void {
    ($this->workTime)('2026-05-30 22:30:00', '2026-05-31 02:30:00');
    $local = ($this->workTime)('2026-06-30 22:30:00', '2026-07-01 02:30:00');
    app(WorkTimeSurchargeType::class)->create([
        'name' => 'Night',
        'surcharge_type_enum' => SurchargeTypeEnum::Night,
        'percentage' => 25,
        'time_from' => '20:00',
        'time_to' => '06:00',
    ]);

    $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-07', '--force' => true])
        ->assertSuccessful();

    expect(WorkTimeSurcharge::query()->sole()->work_time_id)->toBe($local->getKey());
});

test('stored surcharges are never changed', function (): void {
    $type = ($this->sunday)(50);
    ($this->workTime)('2026-06-14 08:00:00', '2026-06-14 12:00:00');
    $type->update(['percentage' => 80]);
    $stored = WorkTimeSurcharge::query()->sole();

    $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-06', '--force' => true])
        ->assertSuccessful();

    expect(WorkTimeSurcharge::query()->sole())
        ->getKey()->toBe($stored->getKey())
        ->percentage->toEqual(50);
});

test('unlocked and running work times are left out', function (): void {
    ($this->workTime)('2026-06-14 08:00:00', '2026-06-14 12:00:00', ['is_locked' => false]);
    ($this->workTime)('2026-06-21 08:00:00', '2026-06-21 12:00:00', ['ended_at' => null]);
    ($this->sunday)();

    $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-06', '--force' => true])
        ->assertSuccessful();

    expect(WorkTimeSurcharge::query()->count())->toBe(0);
});

test('months before the previous one, future months and invalid months are refused', function (string $month): void {
    ($this->workTime)('2026-05-17 08:00:00', '2026-05-17 12:00:00');
    ($this->sunday)();

    $this->artisan('flux:backfill-work-time-surcharges', ['month' => $month, '--force' => true])
        ->assertFailed();

    expect(WorkTimeSurcharge::query()->count())->toBe(0);
})->with(['2026-05', '2026-08', '2026-13', 'june']);

test('a type of another kind is added to a work time with stored surcharges', function (): void {
    ($this->sunday)();
    ($this->workTime)('2026-06-14 18:00:00', '2026-06-14 21:00:00');
    $stored = WorkTimeSurcharge::query()->sole();
    app(WorkTimeSurchargeType::class)->create([
        'name' => 'Night',
        'surcharge_type_enum' => SurchargeTypeEnum::Night,
        'percentage' => 25,
        'time_from' => '20:00',
        'time_to' => '06:00',
    ]);

    foreach (range(1, 2) as $run) {
        $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-06', '--force' => true])
            ->assertSuccessful();
    }

    $added = WorkTimeSurcharge::query()->whereKeyNot($stored->getKey())->sole();

    expect($added->workTimeSurchargeType->name)->toBe('Night')
        ->and($added->minutes)->toBe(180)
        ->and($stored->fresh()->minutes)->toBe($stored->minutes);
});

test('a higher type of the same kind does not pay the same minutes twice', function (): void {
    ($this->sunday)(50);
    ($this->workTime)('2026-06-14 08:00:00', '2026-06-14 12:00:00');
    app(WorkTimeSurchargeType::class)->create([
        'name' => 'Date',
        'surcharge_type_enum' => SurchargeTypeEnum::Date,
        'percentage' => 125,
        'month' => 6,
        'day' => 14,
    ]);

    $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-06', '--force' => true])
        ->expectsOutputToContain('was not added: 1')
        ->expectsOutputToContain('2026-06-14')
        ->assertSuccessful();

    expect(WorkTimeSurcharge::query()->sole()->workTimeSurchargeType->name)->toBe('Sunday');
});

test('the previous month starts at its first day', function (): void {
    ($this->workTime)('2026-05-31 08:00:00', '2026-05-31 12:00:00');
    $first = ($this->workTime)('2026-06-01 08:00:00', '2026-06-01 12:00:00');
    app(WorkTimeSurchargeType::class)->create([
        'name' => 'Day',
        'surcharge_type_enum' => SurchargeTypeEnum::Night,
        'percentage' => 25,
        'time_from' => '06:00',
        'time_to' => '20:00',
    ]);

    $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-06', '--force' => true])
        ->assertSuccessful();

    expect(WorkTimeSurcharge::query()->sole()->work_time_id)->toBe($first->getKey());
});

test('pauses inside the work time get no surcharge', function (): void {
    $workTime = ($this->workTime)('2026-06-14 08:00:00', '2026-06-14 12:00:00');
    ($this->workTime)('2026-06-14 10:00:00', '2026-06-14 10:30:00', [
        'is_pause' => true,
        'parent_id' => $workTime->getKey(),
    ]);
    ($this->sunday)();

    $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-06', '--force' => true])
        ->assertSuccessful();

    expect(WorkTimeSurcharge::query()->sole()->minutes)->toBe(210);
});

test('a deleted type still keeps a new type of the same group away', function (): void {
    $deleted = ($this->sunday)(50);
    ($this->workTime)('2026-06-14 08:00:00', '2026-06-14 12:00:00');
    $deleted->delete();
    ($this->sunday)(60);

    $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-06', '--force' => true])
        ->expectsOutputToContain('was not added: 1')
        ->assertSuccessful();

    expect(WorkTimeSurcharge::query()->sole()->work_time_surcharge_type_id)->toBe($deleted->getKey());
});

test('a month with a closed payroll run is left out until it is opened again', function (bool $isArchived): void {
    ($this->workTime)('2026-06-14 08:00:00', '2026-06-14 12:00:00');
    ($this->sunday)();
    $payrollRun = app(PayrollRun::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'period' => '2026-06-01',
        'state' => PayrollRunStateEnum::Closed,
    ]);

    if ($isArchived) {
        $this->employee->deleteQuietly();
    }

    $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-06', '--force' => true])
        ->expectsOutputToContain('payroll run of the month is closed')
        ->assertSuccessful();

    expect(WorkTimeSurcharge::query()->count())->toBe(0);

    $payrollRun->update(['state' => PayrollRunStateEnum::Open]);

    $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-06', '--force' => true])
        ->assertSuccessful();

    expect(WorkTimeSurcharge::query()->sole()->minutes)->toBe(240);
})->with(['employee' => false, 'archived employee' => true]);

test('without anything to calculate the command says so', function (): void {
    $this->artisan('flux:backfill-work-time-surcharges', ['month' => '2026-06'])
        ->expectsOutputToContain('Nothing to calculate.')
        ->assertSuccessful();
});
