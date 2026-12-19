<?php

use Carbon\Carbon;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\EmployeeCanCreateEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\AbsenceType;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDay;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\WorkTime;
use FluxErp\Models\WorkTimeModel;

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
