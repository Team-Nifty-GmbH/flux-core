<?php

use Carbon\Carbon;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\EmployeeCanCreateEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Livewire\HumanResources\AttendanceOverviewRow;
use FluxErp\Livewire\HumanResources\WorkTimes;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\AbsenceType;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDay;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\User;
use FluxErp\Models\WorkTime;
use FluxErp\Models\WorkTimeModel;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use TeamNiftyGmbH\DataTable\Helpers\SessionFilter;

beforeEach(function (): void {
    $this->workTimeModel = app(WorkTimeModel::class)->create([
        'name' => 'Standard 40h',
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 30,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff,
        'is_active' => true,
    ]);

    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $this->employee->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
        'valid_from' => now()->subYear(),
        'valid_until' => null,
        'annual_vacation_days' => 30,
    ]);
});

function employeeDayOf(Employee $employee, string $date): ?EmployeeDay
{
    return resolve_static(EmployeeDay::class, 'query')
        ->where('employee_id', $employee->getKey())
        ->whereDate('date', $date)
        ->first();
}

function lockedDailyWorkTime(Employee $employee, Carbon $start, Carbon $end, array $attributes = []): WorkTime
{
    return $employee->workTimes()->create(array_merge([
        'user_id' => $employee->user_id,
        'started_at' => $start->copy()->utc(),
        'ended_at' => $end->copy()->utc(),
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => true,
    ], $attributes));
}

test('closing a day from a work time includes an absence ending on that day', function (): void {
    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Vacation',
        'code' => 'VAC',
        'color' => '#0891b2',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
        'affects_vacation' => true,
        'is_active' => true,
    ]);

    $day = Carbon::now()->next(Carbon::MONDAY)->startOfDay();

    app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'start_date' => $day,
        'end_date' => $day,
        'day_part' => AbsenceRequestDayPartEnum::FirstHalf,
        'state' => AbsenceRequestStateEnum::Approved,
    ]);

    lockedDailyWorkTime($this->employee, $day->copy()->setTime(12, 0), $day->copy()->setTime(16, 0));

    $employeeDay = employeeDayOf($this->employee, $day->toDateString());

    expect($employeeDay)->not->toBeNull()
        ->and($employeeDay->vacation_days_used)->toEqual(0.5)
        ->and($employeeDay->plus_minus_overtime_hours)->toEqual(0)
        ->and($employeeDay->absenceRequests()->count())->toBe(1);
});

test('a work time belongs to the day of its start in the display timezone', function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);

    $day = Carbon::now('Europe/Berlin')->next(Carbon::MONDAY)->startOfDay();

    lockedDailyWorkTime($this->employee, $day->copy()->setTime(0, 30), $day->copy()->setTime(8, 0));

    expect(employeeDayOf($this->employee, $day->toDateString())?->actual_hours)->toEqual(7.5)
        ->and(employeeDayOf($this->employee, $day->copy()->subDay()->toDateString()))->toBeNull();
});

test('a pause after midnight belongs to the day of its daily work time', function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);

    $day = Carbon::now('Europe/Berlin')->next(Carbon::MONDAY)->startOfDay();
    $nextDay = $day->copy()->addDay();

    $parent = lockedDailyWorkTime($this->employee, $day->copy()->setTime(20, 0), $nextDay->copy()->setTime(4, 0));
    lockedDailyWorkTime(
        $this->employee,
        $nextDay->copy()->setTime(1, 0),
        $nextDay->copy()->setTime(1, 30),
        ['is_pause' => true, 'parent_id' => $parent->getKey()]
    );

    expect(employeeDayOf($this->employee, $day->toDateString())?->actual_hours)->toEqual(7.5)
        ->and(employeeDayOf($this->employee, $nextDay->toDateString()))->toBeNull();
});

test('the break minutes of a night shift hold its pause after midnight and its paused time', function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);

    $day = Carbon::now('Europe/Berlin')->next(Carbon::MONDAY)->startOfDay();
    $nextDay = $day->copy()->addDay();

    lockedDailyWorkTime(
        $this->employee,
        $day->copy()->setTime(0, 30),
        $day->copy()->setTime(8, 30),
        ['paused_time_ms' => 900000]
    );
    $lateShift = lockedDailyWorkTime(
        $this->employee,
        $day->copy()->setTime(22, 0),
        $nextDay->copy()->setTime(2, 0)
    );
    lockedDailyWorkTime(
        $this->employee,
        $nextDay->copy()->setTime(1, 0),
        $nextDay->copy()->setTime(1, 30),
        ['is_pause' => true, 'parent_id' => $lateShift->getKey()]
    );

    expect(employeeDayOf($this->employee, $day->toDateString())?->break_minutes)->toEqual(45)
        ->and(employeeDayOf($this->employee, $nextDay->toDateString()))->toBeNull();
});

test('a pause after midnight counts as stamped break for the automatic break', function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);
    $this->workTimeModel->update(['break_rules' => [['after_hours' => 6, 'value' => 30, 'is_percentage' => false]]]);

    $day = Carbon::now('Europe/Berlin')->next(Carbon::MONDAY)->startOfDay();
    $nextDay = $day->copy()->addDay();

    $parent = lockedDailyWorkTime($this->employee, $day->copy()->setTime(20, 0), $nextDay->copy()->setTime(4, 0));
    lockedDailyWorkTime(
        $this->employee,
        $nextDay->copy()->setTime(1, 0),
        $nextDay->copy()->setTime(1, 20),
        ['is_pause' => true, 'parent_id' => $parent->getKey()]
    );

    $employeeDay = employeeDayOf($this->employee, $day->toDateString());

    expect($employeeDay?->automatic_break_minutes)->toEqual(10)
        ->and($employeeDay->actual_hours)->toEqual(7.5);
});

test('the close command closes yesterday in the display timezone', function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);

    $monday = Carbon::now('Europe/Berlin')->next(Carbon::MONDAY)->startOfDay();
    $this->travelTo($monday->copy()->addDay()->setTime(0, 30));

    $this->artisan('flux:close-employee-day')->assertSuccessful();

    expect(employeeDayOf($this->employee, $monday->toDateString()))->not->toBeNull();
});

test('moving a locked work time to the previous day recloses the old day', function (): void {
    $day = Carbon::now()->next(Carbon::TUESDAY)->startOfDay();

    $workTime = lockedDailyWorkTime($this->employee, $day->copy()->setTime(7, 0), $day->copy()->setTime(15, 0));
    expect(employeeDayOf($this->employee, $day->toDateString())?->actual_hours)->toEqual(8);

    $workTime->update([
        'started_at' => $day->copy()->subDay()->setTime(8, 0),
        'ended_at' => $day->copy()->subDay()->setTime(16, 0),
    ]);

    expect(employeeDayOf($this->employee, $day->toDateString())?->actual_hours)->toEqual(0)
        ->and(employeeDayOf($this->employee, $day->copy()->subDay()->toDateString())?->actual_hours)->toEqual(8);
});

test('moving a locked work time to another employee recloses the day of the previous employee', function (): void {
    $day = Carbon::now()->next(Carbon::TUESDAY)->startOfDay();

    $otherEmployee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Other',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    $workTime = lockedDailyWorkTime($this->employee, $day->copy()->setTime(7, 0), $day->copy()->setTime(15, 0));
    expect(employeeDayOf($this->employee, $day->toDateString())?->actual_hours)->toEqual(8);

    $workTime->update(['employee_id' => $otherEmployee->getKey(), 'user_id' => null]);

    expect(employeeDayOf($this->employee, $day->toDateString())?->actual_hours)->toEqual(0);
});

test('linking a user to an employee closes the days of its work times in the display timezone', function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);

    $user = User::factory()->create(['is_active' => true]);
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Linked',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);
    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $employee->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
        'valid_from' => now()->subYear(),
        'annual_vacation_days' => 30,
    ]);

    $day = Carbon::now('Europe/Berlin')->next(Carbon::MONDAY)->startOfDay();
    app(WorkTime::class)->create([
        'user_id' => $user->getKey(),
        'started_at' => $day->copy()->setTime(0, 30)->utc(),
        'ended_at' => $day->copy()->setTime(8, 0)->utc(),
        'is_daily_work_time' => true,
        'is_locked' => true,
    ]);

    $employee->update(['user_id' => $user->getKey()]);

    expect(employeeDayOf($employee, $day->toDateString())?->actual_hours)->toEqual(7.5)
        ->and(employeeDayOf($employee, $day->copy()->subDay()->toDateString()))->toBeNull();
});

test('the work times of a day in the attendance overview are those of the display timezone', function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);

    $day = Carbon::now('Europe/Berlin')->next(Carbon::MONDAY)->startOfDay();
    $workTime = lockedDailyWorkTime($this->employee, $day->copy()->setTime(0, 30), $day->copy()->setTime(8, 0));
    $otherDay = lockedDailyWorkTime(
        $this->employee,
        $day->copy()->subDay()->setTime(10, 0),
        $day->copy()->subDay()->setTime(12, 0)
    );

    Livewire::actingAs($this->user)
        ->test(AttendanceOverviewRow::class, [
            'lazy' => false,
            'employeeId' => $this->employee->getKey(),
            'year' => $day->year,
            'month' => $day->month,
            'calendarDays' => [],
            'absenceTypes' => [],
            'departmentId' => 0,
        ])
        ->call('showWorkTime', $day->toDateString());

    $query = WorkTime::query();
    (SessionFilter::retrieve(Livewire::new(WorkTimes::class)->getCacheKey())->getClosure())($query);

    expect($query->pluck('id')->all())->toBe([$workTime->getKey()])
        ->and($otherDay->exists)->toBeTrue();
});

test('the work times of a month in the attendance overview are those of the display timezone', function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);

    $month = Carbon::now('Europe/Berlin')->addMonthNoOverflow()->startOfMonth();
    $nextMonth = $month->copy()->addMonth();
    $firstDay = lockedDailyWorkTime($this->employee, $month->copy()->setTime(0, 30), $month->copy()->setTime(8, 0));
    $lastDay = lockedDailyWorkTime(
        $this->employee,
        $nextMonth->copy()->subDay()->setTime(10, 0),
        $nextMonth->copy()->subDay()->setTime(12, 0)
    );
    lockedDailyWorkTime(
        $this->employee,
        $month->copy()->subDay()->setTime(10, 0),
        $month->copy()->subDay()->setTime(12, 0)
    );
    lockedDailyWorkTime(
        $this->employee,
        $nextMonth->copy()->setTime(0, 30),
        $nextMonth->copy()->setTime(8, 0)
    );

    Livewire::actingAs($this->user)
        ->test(AttendanceOverviewRow::class, [
            'lazy' => false,
            'employeeId' => $this->employee->getKey(),
            'year' => $month->year,
            'month' => $month->month,
            'calendarDays' => [],
            'absenceTypes' => [],
            'departmentId' => 0,
        ])
        ->call('showWorkTime')
        ->assertRedirectToRoute('human-resources.work-times');

    $query = WorkTime::query();
    (SessionFilter::retrieve(Livewire::new(WorkTimes::class)->getCacheKey())->getClosure())($query);

    expect($query->orderBy('id')->pluck('id')->all())->toBe([$firstDay->getKey(), $lastDay->getKey()]);
});

test('a pause after midnight is listed in the attendance overview on the day of its daily work time', function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);

    $day = Carbon::now('Europe/Berlin')->next(Carbon::MONDAY)->startOfDay();
    $nextDay = $day->copy()->addDay();

    $parent = lockedDailyWorkTime($this->employee, $day->copy()->setTime(20, 0), $nextDay->copy()->setTime(4, 0));
    $pause = lockedDailyWorkTime(
        $this->employee,
        $nextDay->copy()->setTime(1, 0),
        $nextDay->copy()->setTime(1, 30),
        ['is_pause' => true, 'parent_id' => $parent->getKey()]
    );

    $workTimesOf = function (Carbon $date): array {
        Livewire::actingAs($this->user)
            ->test(AttendanceOverviewRow::class, [
                'lazy' => false,
                'employeeId' => $this->employee->getKey(),
                'year' => $date->year,
                'month' => $date->month,
                'calendarDays' => [],
                'absenceTypes' => [],
                'departmentId' => 0,
            ])
            ->call('showWorkTime', $date->toDateString());

        $query = WorkTime::query();
        (SessionFilter::retrieve(Livewire::new(WorkTimes::class)->getCacheKey())->getClosure())($query);

        return $query->orderBy('id')->pluck('id')->all();
    };

    expect($workTimesOf($day))->toBe([$parent->getKey(), $pause->getKey()])
        ->and($workTimesOf($nextDay))->toBe([]);
});

test('locking a work time and moving it in one save leaves the unclosed old day alone', function (): void {
    $day = Carbon::now()->next(Carbon::TUESDAY)->startOfDay();

    $workTime = $this->employee->workTimes()->create([
        'user_id' => $this->user->getKey(),
        'started_at' => $day->copy()->setTime(7, 0),
        'is_daily_work_time' => true,
        'is_locked' => false,
    ]);

    $workTime->update([
        'started_at' => $day->copy()->addDay()->setTime(7, 0),
        'ended_at' => $day->copy()->addDay()->setTime(15, 0),
        'is_locked' => true,
    ]);

    expect(employeeDayOf($this->employee, $day->toDateString()))->toBeNull()
        ->and(employeeDayOf($this->employee, $day->copy()->addDay()->toDateString())?->actual_hours)->toEqual(8);
});

test('the reclose command moves existing work times to the day of the display timezone', function (): void {
    $day = Carbon::now('Europe/Berlin')->next(Carbon::MONDAY)->startOfDay();

    // Booked before the display timezone was set: counted for the UTC day before
    lockedDailyWorkTime($this->employee, $day->copy()->setTime(0, 30), $day->copy()->setTime(8, 0));
    $untouched = $day->copy()->addDays(2);
    lockedDailyWorkTime($this->employee, $untouched->copy()->setTime(10, 0), $untouched->copy()->setTime(12, 0));
    DB::table('employee_days')->where('employee_id', $this->employee->getKey())
        ->whereDate('date', $untouched->toDateString())
        ->delete();

    $previousUtcDay = $day->copy()->utc()->toDateString();
    expect(employeeDayOf($this->employee, $previousUtcDay)?->actual_hours)->toEqual(7.5);

    config(['flux.display_timezone' => 'Europe/Berlin']);
    $this->artisan('flux:reclose-employee-days-in-display-timezone')->assertSuccessful();

    expect(employeeDayOf($this->employee, $previousUtcDay)?->actual_hours)->toEqual(0)
        ->and(employeeDayOf($this->employee, $day->toDateString())?->actual_hours)->toEqual(7.5)
        ->and(employeeDayOf($this->employee, $untouched->toDateString()))->toBeNull();
});

test('the reclose command creates no employee day for a previous date without one', function (): void {
    config(['flux.display_timezone' => 'Europe/Berlin']);

    $day = Carbon::now('Europe/Berlin')->next(Carbon::MONDAY)->startOfDay();
    lockedDailyWorkTime($this->employee, $day->copy()->setTime(0, 30), $day->copy()->setTime(8, 0));

    $previousUtcDay = $day->copy()->utc()->toDateString();
    expect(employeeDayOf($this->employee, $previousUtcDay))->toBeNull();

    $this->artisan('flux:reclose-employee-days-in-display-timezone')->assertSuccessful();

    expect(employeeDayOf($this->employee, $previousUtcDay))->toBeNull()
        ->and(employeeDayOf($this->employee, $day->toDateString())?->actual_hours)->toEqual(7.5);
});
