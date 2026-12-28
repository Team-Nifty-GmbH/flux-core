<?php

use Carbon\Carbon;
use FluxErp\Actions\AbsenceRequest\CreateAbsenceRequest;
use FluxErp\Actions\EmployeeDay\CloseEmployeeDay;
use FluxErp\Actions\WorkTime\UpdateLockedWorkTime;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\EmployeeCanCreateEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Models\AbsenceType;
use FluxErp\Models\Employee;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\User;
use FluxErp\Models\WorkTimeModel;
use Illuminate\Validation\ValidationException;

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
        'employment_date' => now()->subYear(),
        'is_active' => true,
    ]);

    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $this->employee->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
        'valid_from' => now()->subYear(),
        'annual_vacation_days' => 30,
    ]);

    $this->absenceType = app(AbsenceType::class)->create([
        'name' => 'Appointment',
        'code' => 'APP',
        'color' => '#0891b2',
        'employee_can_create' => EmployeeCanCreateEnum::Yes,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
        'affects_vacation' => false,
        'is_active' => true,
    ]);
});

test('an absence request cannot end before it starts', function (): void {
    $day = Carbon::now()->next(Carbon::MONDAY);

    expect(fn () => CreateAbsenceRequest::make([
        'employee_id' => $this->employee->getKey(),
        'absence_type_id' => $this->absenceType->getKey(),
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => $day->toDateString(),
        'end_date' => $day->copy()->subDays(3)->toDateString(),
    ])->validate())
        ->toThrow(ValidationException::class);
});

test('a locked work time can be moved to an employee without a user of the same id', function (): void {
    $employee = app(Employee::class)->forceFill([
        'id' => resolve_static(User::class, 'query')->withTrashed()->max('id') + 100,
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Other',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);
    $employee->save();

    $workTime = $this->employee->workTimes()->create([
        'user_id' => $this->user->getKey(),
        'started_at' => now()->subDay()->setTime(8, 0),
        'ended_at' => now()->subDay()->setTime(12, 0),
        'is_locked' => true,
    ]);

    $updated = UpdateLockedWorkTime::make([
        'id' => $workTime->getKey(),
        'user_id' => null,
        'employee_id' => $employee->getKey(),
    ])
        ->validate()
        ->execute();

    expect($updated->employee_id)->toBe($employee->getKey());
});

test('break minutes of an employee day are positive and include paused time', function (): void {
    $day = Carbon::now()->next(Carbon::MONDAY);

    $parent = $this->employee->workTimes()->create([
        'started_at' => $day->copy()->setTime(8, 0),
        'ended_at' => $day->copy()->setTime(17, 0),
        'paused_time_ms' => 15 * 60000,
        'is_daily_work_time' => true,
        'is_locked' => true,
    ]);
    $this->employee->workTimes()->create([
        'parent_id' => $parent->getKey(),
        'started_at' => $day->copy()->setTime(12, 0),
        'ended_at' => $day->copy()->setTime(12, 30),
        'is_daily_work_time' => true,
        'is_pause' => true,
        'is_locked' => true,
    ]);

    expect(CloseEmployeeDay::calculateDayData($this->employee->fresh(), $day)->get('break_minutes'))
        ->toEqual(45);
});
