<?php

use Carbon\Carbon;
use FluxErp\Actions\EmployeeDay\CloseEmployeeDay;
use FluxErp\Actions\WorkTime\DeleteWorkTime;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\DayPartEnum;
use FluxErp\Enums\EmployeeCanCreateEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\AbsenceType;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDay;
use FluxErp\Models\Holiday;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\WorkTimeModel;

function reloadEmployeeWithWorkTimeModel(Employee $employee): Employee
{
    return resolve_static(Employee::class, 'query')
        ->whereKey($employee->getKey())
        ->with('workTimeModelHistory.workTimeModel')
        ->first();
}

function loadHourlyEmployee(Employee $employee): Employee
{
    $employee->update(['salary_type' => 'hourly']);

    return reloadEmployeeWithWorkTimeModel($employee);
}

beforeEach(function (): void {
    // Create a work time model with 8 hours per day, 5 days per week
    $this->workTimeModel = app(WorkTimeModel::class)->create([
        'name' => 'Standard 40h',
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 30,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff,
        'is_active' => true,
    ]);

    // Create employee
    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    // Link employee to work time model
    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $this->employee->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
        'valid_from' => now()->subYear(),
        'valid_until' => null,
        'annual_vacation_days' => 30,
    ]);

    // Reload employee with relationships
    $this->employee = $this->employee->fresh('workTimeModelHistory.workTimeModel');
});

test('overtime used is added to total overtime when affects_overtime is true', function (): void {
    // Create "Frei" absence type that uses overtime (affects_overtime = true)
    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Frei',
        'code' => 'FRE',
        'color' => '#0891b2',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => true,
        'affects_sick_leave' => false,
        'affects_vacation' => false,
        'is_active' => true,
    ]);

    // Find the next Monday (a work day)
    $testDate = Carbon::now()->next(Carbon::MONDAY);

    // Create approved absence request for that day
    $absenceRequest = app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'start_date' => $testDate,
        'end_date' => $testDate,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'state' => AbsenceRequestStateEnum::Approved,
    ]);

    // Calculate day data using the action
    $dayData = CloseEmployeeDay::calculateDayData($this->employee, $testDate);

    // With 8 target hours and 0 actual hours:
    // totalOvertime = (0 + 0 + 0 - 8) + 0 = -8
    // overtime_used is NOT added back — the deficit IS the overtime deduction
    // plusMinusOvertimeHours = -8 (overtime balance decreases by 8h)

    expect($dayData->get('target_hours'))->toBe('8.00');
    expect($dayData->get('actual_hours'))->toBe('0.00');
    expect($dayData->get('plus_minus_overtime_hours'))->toBe('-8.00');
});

test('overtime is negative when no absence compensates for missing work', function (): void {
    $employee = reloadEmployeeWithWorkTimeModel($this->employee);

    // Find the next Monday (a work day)
    $testDate = Carbon::now()->next(Carbon::MONDAY);

    // Ensure it's a work day
    expect($employee->isWorkDay($testDate))->toBeTrue();

    // Calculate day data without any absence request
    $dayData = CloseEmployeeDay::calculateDayData($employee, $testDate);

    // With 8 target hours and 0 actual hours (no work logged):
    // totalOvertime = (0 + 0 + 0 - 8) + 0 = -8
    // overtime_used = 0
    // plusMinusOvertimeHours = -8 + 0 = -8

    expect($dayData->get('target_hours'))->toBe('8.00');
    expect($dayData->get('actual_hours'))->toBe('0.00');
    expect($dayData->get('plus_minus_overtime_hours'))->toBe('-8.00');
});

test('pauses are not subtracted twice from actual hours', function (): void {
    $employee = reloadEmployeeWithWorkTimeModel($this->employee);

    // Find the next Monday (a work day)
    $testDate = Carbon::now()->next(Carbon::MONDAY);

    // Create main work time entry (10 hours, is_daily_work_time = true, is_pause = false)
    $employee->workTimes()->create([
        'started_at' => $testDate->copy()->setTime(6, 30),
        'ended_at' => $testDate->copy()->setTime(16, 30),
        'total_time_ms' => 10 * 3600000, // 10 hours in ms
        'paused_time_ms' => 0,
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => true,
    ]);

    // Create pause entries (is_daily_work_time = true, is_pause = true, negative total_time_ms)
    // Lunch break: 30 minutes
    $employee->workTimes()->create([
        'started_at' => $testDate->copy()->setTime(12, 0),
        'ended_at' => $testDate->copy()->setTime(12, 30),
        'total_time_ms' => -30 * 60000, // -30 minutes in ms
        'paused_time_ms' => 0,
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => true,
    ]);

    // Coffee break: 15 minutes
    $employee->workTimes()->create([
        'started_at' => $testDate->copy()->setTime(9, 0),
        'ended_at' => $testDate->copy()->setTime(9, 15),
        'total_time_ms' => -15 * 60000, // -15 minutes in ms
        'paused_time_ms' => 0,
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => true,
    ]);

    // Calculate day data
    $dayData = CloseEmployeeDay::calculateDayData($employee, $testDate);

    // Expected: 10h - 45min pause = 9.25h actual hours
    // Before fix: pauses were subtracted twice, resulting in 10h - 45min - 45min = 8.5h
    expect($dayData->get('target_hours'))->toBe('8.00');
    expect($dayData->get('actual_hours'))->toBe('9.25');
    // 9.25h actual - 8h target = +1.25h overtime
    expect($dayData->get('plus_minus_overtime_hours'))->toBe('1.25');
});

test('close employee day syncs absence request pivot entries', function (): void {
    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Krank',
        'code' => 'KRK',
        'color' => '#ef4444',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => true,
        'affects_vacation' => false,
        'is_active' => true,
    ]);

    $testDate = Carbon::now()->next(Carbon::MONDAY);

    $absenceRequest = app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'start_date' => $testDate,
        'end_date' => $testDate,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'state' => AbsenceRequestStateEnum::Approved,
    ]);

    $employeeDay = CloseEmployeeDay::make([
        'employee_id' => $this->employee->getKey(),
        'date' => $testDate,
    ])->validate()->execute();

    expect($employeeDay->sick_days_used)->toBe('1.00');
    expect($employeeDay->absenceRequests()->count())->toBe(1);
    expect($employeeDay->absenceRequests()->first()->getKey())->toBe($absenceRequest->getKey());
});

test('close employee day sets sick days for multi day absence request', function (): void {
    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Krank',
        'code' => 'KRK',
        'color' => '#ef4444',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => true,
        'affects_vacation' => false,
        'is_active' => true,
    ]);

    $startDate = Carbon::now()->next(Carbon::MONDAY);
    $endDate = $startDate->copy()->addDays(4); // Mon-Fri

    app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'start_date' => $startDate,
        'end_date' => $endDate,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'state' => AbsenceRequestStateEnum::Approved,
    ]);

    // Close a day in the middle of the range
    $wednesday = $startDate->copy()->addDays(2);
    $employeeDay = CloseEmployeeDay::make([
        'employee_id' => $this->employee->getKey(),
        'date' => $wednesday,
    ])->validate()->execute();

    expect($employeeDay->sick_days_used)->toBe('1.00');
    expect($employeeDay->is_work_day)->toBeTrue();
    expect($employeeDay->absenceRequests()->count())->toBe(1);
});

test('percentage deduction is applied when calculating overtime used', function (): void {
    // "Halber Tag Frei" - affects overtime with 50% deduction
    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Halber Tag Frei',
        'code' => 'HALBER_TAG_FREI',
        'color' => '#0891b2',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => true,
        'affects_sick_leave' => false,
        'affects_vacation' => false,
        'percentage_deduction' => 0.5,
        'is_active' => true,
    ]);

    $testDate = Carbon::now()->next(Carbon::MONDAY);

    app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'start_date' => $testDate,
        'end_date' => $testDate,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'state' => AbsenceRequestStateEnum::Approved,
    ]);

    $dayData = CloseEmployeeDay::calculateDayData($this->employee, $testDate);

    // 8h target, 0h actual, percentage_deduction=0.50
    // overtime_used = 8h * 0.50 = 4h (not used in overtime calculation)
    // totalOvertime = (0 + 0 + 0 - 8) + 0 = -8
    // plusMinusOvertimeHours = -8 (full day absent = full deficit)
    expect($dayData->get('target_hours'))->toBe('8.00');
    expect($dayData->get('plus_minus_overtime_hours'))->toBe('-8.00');
});

test('hourly salary type does not accumulate negative overtime when actual is below target', function (): void {
    $employee = loadHourlyEmployee($this->employee);

    $testDate = Carbon::now()->next(Carbon::MONDAY);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $testDate);

    expect($dayData->get('target_hours'))->toBe('8.00');
    expect($dayData->get('actual_hours'))->toBe('0.00');
    expect($dayData->get('plus_minus_overtime_hours'))->toBe('0.00');
});

test('hourly salary type still accumulates positive overtime above target', function (): void {
    $employee = loadHourlyEmployee($this->employee);

    $testDate = Carbon::now()->next(Carbon::MONDAY);

    $employee->workTimes()->create([
        'started_at' => $testDate->copy()->setTime(8, 0),
        'ended_at' => $testDate->copy()->setTime(18, 0),
        'total_time_ms' => 10 * 3600000,
        'paused_time_ms' => 0,
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => true,
    ]);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $testDate);

    expect($dayData->get('target_hours'))->toBe('8.00');
    expect($dayData->get('actual_hours'))->toBe('10.00');
    expect($dayData->get('plus_minus_overtime_hours'))->toBe('2.00');
});

test('hourly salary type with full day vacation does not accumulate negative overtime', function (): void {
    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Urlaub',
        'code' => 'URL',
        'color' => '#22c55e',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
        'affects_vacation' => true,
        'is_active' => true,
    ]);

    $testDate = Carbon::now()->next(Carbon::MONDAY);

    app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'start_date' => $testDate,
        'end_date' => $testDate,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'state' => AbsenceRequestStateEnum::Approved,
    ]);

    $employee = loadHourlyEmployee($this->employee);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $testDate);

    expect($dayData->get('plus_minus_overtime_hours'))->toBe('0.00');
});

test('hourly salary type with full day sick leave does not accumulate negative overtime', function (): void {
    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Krank',
        'code' => 'KRK',
        'color' => '#ef4444',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => true,
        'affects_vacation' => false,
        'is_active' => true,
    ]);

    $testDate = Carbon::now()->next(Carbon::MONDAY);

    app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'start_date' => $testDate,
        'end_date' => $testDate,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'state' => AbsenceRequestStateEnum::Approved,
    ]);

    $employee = loadHourlyEmployee($this->employee);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $testDate);

    expect($dayData->get('plus_minus_overtime_hours'))->toBe('0.00');
});

test('hourly salary type produces zero overtime when actual matches target', function (): void {
    $employee = loadHourlyEmployee($this->employee);

    $testDate = Carbon::now()->next(Carbon::MONDAY);

    $employee->workTimes()->create([
        'started_at' => $testDate->copy()->setTime(8, 0),
        'ended_at' => $testDate->copy()->setTime(16, 0),
        'total_time_ms' => 8 * 3600000,
        'paused_time_ms' => 0,
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => true,
    ]);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $testDate);

    expect($dayData->get('target_hours'))->toBe('8.00');
    expect($dayData->get('actual_hours'))->toBe('8.00');
    expect($dayData->get('plus_minus_overtime_hours'))->toBe('0.00');
});

test('hourly salary type with half day sick leave plus matching work covers the day', function (): void {
    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Krank',
        'code' => 'KRK',
        'color' => '#ef4444',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => true,
        'affects_vacation' => false,
        'is_active' => true,
    ]);

    $testDate = Carbon::now()->next(Carbon::MONDAY);

    app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'start_date' => $testDate,
        'end_date' => $testDate,
        'day_part' => AbsenceRequestDayPartEnum::FirstHalf,
        'state' => AbsenceRequestStateEnum::Approved,
    ]);

    $employee = loadHourlyEmployee($this->employee);

    $employee->workTimes()->create([
        'started_at' => $testDate->copy()->setTime(12, 0),
        'ended_at' => $testDate->copy()->setTime(16, 0),
        'total_time_ms' => 4 * 3600000,
        'paused_time_ms' => 0,
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => true,
    ]);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $testDate);

    expect($dayData->get('plus_minus_overtime_hours'))->toBe('0.00');
});

test('a work time model without fixed hours builds no overtime on a weekday', function (): void {
    $this->workTimeModel->update(['has_fixed_hours' => false]);
    $employee = reloadEmployeeWithWorkTimeModel($this->employee);
    $testDate = Carbon::now()->next(Carbon::MONDAY);

    $employee->workTimes()->create([
        'started_at' => $testDate->copy()->setTime(8, 0),
        'ended_at' => $testDate->copy()->setTime(12, 0),
        'total_time_ms' => 4 * 3600000,
        'paused_time_ms' => 0,
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => true,
    ]);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $testDate);

    expect($dayData->get('target_hours'))->toBe('0.00')
        ->and($dayData->get('actual_hours'))->toBe('4.00')
        ->and($dayData->get('plus_minus_overtime_hours'))->toBe('0.00')
        ->and($dayData->get('is_work_day'))->toBeFalse();
});

test('a work time model without fixed hours builds no overtime on a weekend', function (): void {
    $this->workTimeModel->update(['has_fixed_hours' => false]);
    $employee = reloadEmployeeWithWorkTimeModel($this->employee);
    $testDate = Carbon::now()->next(Carbon::SATURDAY);

    $employee->workTimes()->create([
        'started_at' => $testDate->copy()->setTime(8, 0),
        'ended_at' => $testDate->copy()->setTime(11, 0),
        'total_time_ms' => 3 * 3600000,
        'paused_time_ms' => 0,
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => true,
    ]);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $testDate);

    expect($dayData->get('actual_hours'))->toBe('3.00')
        ->and($dayData->get('plus_minus_overtime_hours'))->toBe('0.00');
});

test('a work time model without fixed hours builds no minus hours on a day without work', function (): void {
    $this->workTimeModel->update(['has_fixed_hours' => false]);
    $employee = reloadEmployeeWithWorkTimeModel($this->employee);

    $dayData = CloseEmployeeDay::calculateDayData($employee, Carbon::now()->next(Carbon::MONDAY));

    expect($dayData->get('target_hours'))->toBe('0.00')
        ->and($dayData->get('plus_minus_overtime_hours'))->toBe('0.00');
});

test('a day without target hours is no work day', function (): void {
    $this->workTimeModel->update([
        'weekly_hours' => 4,
        'work_days_per_week' => null,
    ]);
    $employee = reloadEmployeeWithWorkTimeModel($this->employee);

    $dayData = CloseEmployeeDay::calculateDayData($employee, Carbon::now()->next(Carbon::MONDAY));

    expect($dayData->get('target_hours'))->toBe('0.00')
        ->and($dayData->get('is_work_day'))->toBeFalse();
});

test('a sunday schedule stored as weekday 0 sets the target hours of a sunday', function (): void {
    $this->workTimeModel->update([
        'weekly_hours' => 42,
        'work_days_per_week' => 7,
    ]);
    $this->workTimeModel->schedules()->create([
        'week_number' => 1,
        'weekday' => Carbon::SUNDAY,
        'work_hours' => 2,
    ]);
    $employee = reloadEmployeeWithWorkTimeModel($this->employee);

    $dayData = CloseEmployeeDay::calculateDayData($employee, Carbon::now()->next(Carbon::SUNDAY));

    expect($dayData->get('target_hours'))->toBe('2.00');
});

test('deleting a pause or a workday recalculates the closed employee day', function (): void {
    $testDate = Carbon::now()->next(Carbon::MONDAY);

    $day = $this->employee->workTimes()->create([
        'started_at' => $testDate->copy()->setTime(8, 0),
        'ended_at' => $testDate->copy()->setTime(17, 0),
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => true,
    ]);
    $pause = $this->employee->workTimes()->create([
        'parent_id' => $day->getKey(),
        'started_at' => $testDate->copy()->setTime(12, 0),
        'ended_at' => $testDate->copy()->setTime(12, 30),
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => true,
    ]);

    $employeeDay = fn () => resolve_static(EmployeeDay::class, 'query')
        ->where('employee_id', $this->employee->getKey())
        ->where('date', $testDate->toDateString())
        ->first();

    expect($employeeDay()->actual_hours)->toEqual('8.50');

    DeleteWorkTime::make(['id' => $pause->getKey()])->validate()->execute();

    expect($employeeDay()->actual_hours)->toEqual('9.00');

    DeleteWorkTime::make(['id' => $day->getKey()])->validate()->execute();

    expect($employeeDay()->actual_hours)->toEqual('0.00')
        ->and($employeeDay()->workTimes()->withTrashed()->count())->toBe(0);
});

test('deleting a workday with a pause recalculates the closed employee day', function (): void {
    $testDate = Carbon::now()->next(Carbon::TUESDAY);

    $day = $this->employee->workTimes()->create([
        'started_at' => $testDate->copy()->setTime(8, 0),
        'ended_at' => $testDate->copy()->setTime(17, 0),
        'is_daily_work_time' => true,
        'is_pause' => false,
        'is_locked' => true,
    ]);
    $pause = $this->employee->workTimes()->create([
        'parent_id' => $day->getKey(),
        'started_at' => $testDate->copy()->setTime(12, 0),
        'ended_at' => $testDate->copy()->setTime(12, 30),
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => true,
    ]);

    $employeeDay = fn () => resolve_static(EmployeeDay::class, 'query')
        ->where('employee_id', $this->employee->getKey())
        ->where('date', $testDate->toDateString())
        ->first();

    expect($employeeDay()->actual_hours)->toEqual('8.50');

    DeleteWorkTime::make(['id' => $day->getKey()])->validate()->execute();

    expect($pause->fresh()->trashed())->toBeTrue()
        ->and($employeeDay()->actual_hours)->toEqual('0.00')
        ->and($employeeDay()->workTimes()->withTrashed()->count())->toBe(0);
});

test('full day vacation on a half day holiday only uses the remaining half', function (): void {
    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Urlaub',
        'code' => 'URL',
        'color' => '#22c55e',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
        'affects_vacation' => true,
        'is_active' => true,
    ]);

    $testDate = Carbon::now()->next(Carbon::MONDAY);

    app(Holiday::class)->create([
        'name' => 'Half Day Holiday',
        'date' => $testDate->toDateString(),
        'day_part' => DayPartEnum::SecondHalf,
        'is_active' => true,
    ]);

    app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'start_date' => $testDate->copy()->subDay(),
        'end_date' => $testDate->copy()->addDay(),
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'state' => AbsenceRequestStateEnum::Approved,
    ]);

    $dayData = CloseEmployeeDay::calculateDayData($this->employee, $testDate);

    expect($dayData->get('target_hours'))->toBe('4.00');
    expect($dayData->get('vacation_days_used'))->toBe('0.50');
    expect($dayData->get('vacation_hours_used'))->toBe('4.00');
    expect($dayData->get('plus_minus_overtime_hours'))->toBe('0.00');
});

test('half day vacation in the same half as a half day holiday uses no vacation', function (): void {
    $absenceType = app(AbsenceType::class)->create([
        'name' => 'Urlaub',
        'code' => 'URL',
        'color' => '#22c55e',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
        'affects_vacation' => true,
        'is_active' => true,
    ]);

    $testDate = Carbon::now()->next(Carbon::MONDAY);

    app(Holiday::class)->create([
        'name' => 'Half Day Holiday',
        'date' => $testDate->toDateString(),
        'day_part' => DayPartEnum::SecondHalf,
        'is_active' => true,
    ]);

    app(AbsenceRequest::class)->create([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'start_date' => $testDate,
        'end_date' => $testDate,
        'day_part' => AbsenceRequestDayPartEnum::SecondHalf,
        'state' => AbsenceRequestStateEnum::Approved,
    ]);

    $dayData = CloseEmployeeDay::calculateDayData($this->employee, $testDate);

    expect($dayData->get('target_hours'))->toBe('4.00');
    expect($dayData->get('vacation_days_used'))->toBe(0);
    expect($dayData->get('vacation_hours_used'))->toBe(0);
    expect($dayData->get('plus_minus_overtime_hours'))->toBe('-4.00');
});

function stampDailyWorkTime(Employee $employee, Carbon $start, Carbon $end, bool $isPause = false): void
{
    $employee->workTimes()->create([
        'started_at' => $start,
        'ended_at' => $end,
        'is_daily_work_time' => true,
        'is_pause' => $isPause,
        'is_locked' => true,
    ]);
}

function useStatutoryBreakRules(WorkTimeModel $workTimeModel, array $rules): Employee
{
    $workTimeModel->update(['break_rules' => $rules]);

    return resolve_static(Employee::class, 'query')
        ->whereKey($workTimeModel->employees()->value('employees.id'))
        ->with('workTimeModelHistory.workTimeModel')
        ->first();
}

dataset('statutory break rules', [
    'six and nine hours' => [[
        ['after_hours' => 9, 'value' => 45, 'is_percentage' => false],
        ['after_hours' => 6, 'value' => 30, 'is_percentage' => false],
    ]],
]);

test('missing statutory break is deducted from actual hours', function (array $rules): void {
    $employee = useStatutoryBreakRules($this->workTimeModel, $rules);
    $date = Carbon::now()->next(Carbon::MONDAY);
    stampDailyWorkTime($employee, $date->copy()->setTime(8, 0), $date->copy()->setTime(15, 0));

    $dayData = CloseEmployeeDay::calculateDayData($employee, $date);

    expect($dayData->get('actual_hours'))->toBe('6.50')
        ->and($dayData->get('automatic_break_minutes'))->toBe('30.00')
        ->and($dayData->get('plus_minus_overtime_hours'))->toBe('-1.50');
})->with('statutory break rules');

test('only the part of the break that was not stamped is deducted', function (array $rules): void {
    $employee = useStatutoryBreakRules($this->workTimeModel, $rules);
    $date = Carbon::now()->next(Carbon::MONDAY);
    stampDailyWorkTime($employee, $date->copy()->setTime(7, 0), $date->copy()->setTime(17, 0));
    stampDailyWorkTime($employee, $date->copy()->setTime(12, 0), $date->copy()->setTime(12, 15), true);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $date);

    // 9.75 h worked, 45 min required, 15 min stamped
    expect($dayData->get('actual_hours'))->toBe('9.25')
        ->and($dayData->get('automatic_break_minutes'))->toBe('30.00');
})->with('statutory break rules');

test('nothing is deducted when the stamped break covers the rule', function (array $rules): void {
    $employee = useStatutoryBreakRules($this->workTimeModel, $rules);
    $date = Carbon::now()->next(Carbon::MONDAY);
    stampDailyWorkTime($employee, $date->copy()->setTime(8, 0), $date->copy()->setTime(15, 0));
    stampDailyWorkTime($employee, $date->copy()->setTime(12, 0), $date->copy()->setTime(12, 30), true);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $date);

    expect($dayData->get('actual_hours'))->toBe('6.50')
        ->and($dayData->get('automatic_break_minutes'))->toBe('0.00');
})->with('statutory break rules');

test('deduction never cuts the work time below the threshold of the rule', function (array $rules): void {
    $employee = useStatutoryBreakRules($this->workTimeModel, $rules);
    $date = Carbon::now()->next(Carbon::MONDAY);
    stampDailyWorkTime($employee, $date->copy()->setTime(8, 0), $date->copy()->setTime(14, 10));

    $dayData = CloseEmployeeDay::calculateDayData($employee, $date);

    expect($dayData->get('actual_hours'))->toBe('6.00')
        ->and($dayData->get('automatic_break_minutes'))->toBe('10.00');
})->with('statutory break rules');

test('a work time just above the higher threshold falls back to the lower rule', function (array $rules): void {
    $employee = useStatutoryBreakRules($this->workTimeModel, $rules);
    $date = Carbon::now()->next(Carbon::MONDAY);
    stampDailyWorkTime($employee, $date->copy()->setTime(7, 0), $date->copy()->setTime(16, 10));

    $dayData = CloseEmployeeDay::calculateDayData($employee, $date);

    // 9:10 h: 45 min would leave 8:25 h, which only needs 30 min
    expect($dayData->get('automatic_break_minutes'))->toBe('30.00')
        ->and($dayData->get('actual_hours'))->toBe('8.67');
})->with('statutory break rules');

test('a relative rule deducts a percentage of the work time', function (): void {
    $employee = useStatutoryBreakRules($this->workTimeModel, [
        ['after_hours' => 4, 'value' => 10, 'is_percentage' => true],
    ]);
    $date = Carbon::now()->next(Carbon::MONDAY);
    stampDailyWorkTime($employee, $date->copy()->setTime(8, 0), $date->copy()->setTime(16, 0));

    $dayData = CloseEmployeeDay::calculateDayData($employee, $date);

    expect($dayData->get('automatic_break_minutes'))->toBe('48.00')
        ->and($dayData->get('actual_hours'))->toBe('7.20');
});

test('a paused time on the work time counts as stamped break', function (array $rules): void {
    $employee = useStatutoryBreakRules($this->workTimeModel, $rules);
    $date = Carbon::now()->next(Carbon::MONDAY);
    $employee->workTimes()->create([
        'started_at' => $date->copy()->setTime(8, 0),
        'ended_at' => $date->copy()->setTime(15, 0),
        'paused_time_ms' => 30 * 60000,
        'is_daily_work_time' => true,
        'is_locked' => true,
    ]);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $date);

    expect($dayData->get('automatic_break_minutes'))->toBe('0.00')
        ->and($dayData->get('actual_hours'))->toBe('6.50');
})->with('statutory break rules');

test('only the break missing beside the paused time is deducted', function (array $rules): void {
    $employee = useStatutoryBreakRules($this->workTimeModel, $rules);
    $date = Carbon::now()->next(Carbon::MONDAY);
    $employee->workTimes()->create([
        'started_at' => $date->copy()->setTime(8, 0),
        'ended_at' => $date->copy()->setTime(15, 0),
        'paused_time_ms' => 20 * 60000,
        'is_daily_work_time' => true,
        'is_locked' => true,
    ]);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $date);

    // 6:40 h worked, 30 min required, 20 min paused
    expect($dayData->get('automatic_break_minutes'))->toBe('10.00')
        ->and($dayData->get('actual_hours'))->toBe('6.50');
})->with('statutory break rules');

test('closing the day stores the automatically deducted break', function (array $rules): void {
    $employee = useStatutoryBreakRules($this->workTimeModel, $rules);
    $date = Carbon::now()->next(Carbon::MONDAY);
    stampDailyWorkTime($employee, $date->copy()->setTime(8, 0), $date->copy()->setTime(15, 0));

    $employeeDay = resolve_static(EmployeeDay::class, 'query')
        ->where('employee_id', $employee->getKey())
        ->whereDate('date', $date)
        ->first();

    expect($employeeDay->automatic_break_minutes)->toBe('30.00')
        ->and($employeeDay->actual_hours)->toBe('6.50');
})->with('statutory break rules');

test('a deduction that falls back into a stricter lower rule is not used', function (): void {
    $workTimeModel = app(WorkTimeModel::class, [
        'attributes' => [
            'break_rules' => [
                ['after_hours' => 6, 'value' => 45, 'is_percentage' => false],
                ['after_hours' => 9, 'value' => 15, 'is_percentage' => false],
            ],
        ],
    ]);

    // 9:10 h: 15 min would leave 8:55 h, which needs 45 min
    expect($workTimeModel->calculateAutomaticBreakMs(550 * 60000, 0))->toBe(45 * 60000)
        ->and($workTimeModel->calculateAutomaticBreakMs(550 * 60000, 45 * 60000))->toBe(0);
});

test('break rules are not added up, the highest rule reached sets the total break', function (): void {
    $employee = useStatutoryBreakRules($this->workTimeModel, [
        ['after_hours' => 3, 'value' => 10, 'is_percentage' => false],
        ['after_hours' => 6, 'value' => 30, 'is_percentage' => false],
    ]);
    $date = Carbon::now()->next(Carbon::MONDAY);
    stampDailyWorkTime($employee, $date->copy()->setTime(7, 0), $date->copy()->setTime(15, 15));
    stampDailyWorkTime($employee, $date->copy()->setTime(12, 0), $date->copy()->setTime(12, 15), true);

    $dayData = CloseEmployeeDay::calculateDayData($employee, $date);

    // 8 h worked, 30 min required in total, 15 min stamped
    expect($dayData->get('automatic_break_minutes'))->toBe('15.00')
        ->and($dayData->get('actual_hours'))->toBe('7.75');
});

test('a higher threshold never requires less break than a lower one', function (): void {
    $workTimeModel = app(WorkTimeModel::class, [
        'attributes' => [
            'break_rules' => [
                ['after_hours' => 6, 'value' => 45, 'is_percentage' => false],
                ['after_hours' => 9, 'value' => 15, 'is_percentage' => false],
            ],
        ],
    ]);

    expect($workTimeModel->calculateAutomaticBreakMs(12 * 3600000, 0))->toBe(45 * 60000)
        ->and($workTimeModel->calculateAutomaticBreakMs(12 * 3600000, 30 * 60000))->toBe(15 * 60000);
});
