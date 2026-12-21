<?php

use Carbon\Carbon;
use FluxErp\Actions\Employee\CreateEmployee;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Enums\SurchargeTypeEnum;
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
