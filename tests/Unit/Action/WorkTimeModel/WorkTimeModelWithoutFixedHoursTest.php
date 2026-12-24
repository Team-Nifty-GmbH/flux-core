<?php

use Carbon\Carbon;
use FluxErp\Actions\EmployeeDay\CloseEmployeeDay;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Actions\WorkTimeModel\UpdateWorkTimeModel;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\EmployeeCanCreateEnum;
use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\AbsenceType;
use FluxErp\Models\Employee;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\WorkTimeModel;

test('a work time model without fixed hours is created without fixed hour values', function (): void {
    $workTimeModel = CreateWorkTimeModel::make([
        'name' => 'Hourly',
        'cycle_weeks' => 3,
        'work_days_per_week' => 5,
        'max_overtime_hours' => 20,
        'annual_vacation_days' => 24,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff->value,
        'has_fixed_hours' => false,
    ])
        ->validate()
        ->execute();

    expect($workTimeModel->weekly_hours)->toEqual(0)
        ->and($workTimeModel->cycle_weeks)->toBe(1)
        ->and($workTimeModel->work_days_per_week)->toBe(5)
        ->and($workTimeModel->max_overtime_hours)->toBeNull();
});

test('a work time model with fixed hours still requires weekly hours', function (): void {
    CreateWorkTimeModel::make([
        'name' => 'Standard',
        'cycle_weeks' => 1,
        'annual_vacation_days' => 24,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff->value,
        'has_fixed_hours' => true,
    ])
        ->validate();
})->throws(Illuminate\Validation\ValidationException::class);

test('turning off fixed hours resets the fixed hour values', function (): void {
    $workTimeModel = app(WorkTimeModel::class)->create([
        'name' => 'Standard 40h',
        'cycle_weeks' => 2,
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'max_overtime_hours' => 20,
        'annual_vacation_days' => 24,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff,
        'is_active' => true,
    ]);

    $workTimeModel = UpdateWorkTimeModel::make([
        'id' => $workTimeModel->getKey(),
        'weekly_hours' => 40,
        'has_fixed_hours' => false,
    ])
        ->validate()
        ->execute();

    expect($workTimeModel->weekly_hours)->toEqual(0)
        ->and($workTimeModel->cycle_weeks)->toBe(1)
        ->and($workTimeModel->work_days_per_week)->toBe(5)
        ->and($workTimeModel->max_overtime_hours)->toBeNull();
});

test('vacation is deducted on the work days of a model without fixed hours', function (): void {
    $workTimeModel = CreateWorkTimeModel::make([
        'name' => 'Hourly',
        'work_days_per_week' => 5,
        'annual_vacation_days' => 24,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff->value,
        'has_fixed_hours' => false,
    ])
        ->validate()
        ->execute();

    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'employment_date' => now()->startOfYear(),
        'is_active' => true,
    ]);

    app(EmployeeWorkTimeModel::class)->create([
        'employee_id' => $employee->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
        'valid_from' => now()->startOfYear(),
        'annual_vacation_days' => 24,
    ]);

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

    $monday = Carbon::create(now()->year, 6)->startOfWeek();
    $absenceRequest = app(AbsenceRequest::class)->create([
        'employee_id' => $employee->getKey(),
        'absence_type_id' => $absenceType->getKey(),
        'start_date' => $monday,
        'end_date' => $monday->copy()->addDays(6),
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'state' => AbsenceRequestStateEnum::Approved,
    ]);

    $dayData = CloseEmployeeDay::calculateDayData($employee->fresh(), $monday->copy());

    expect($absenceRequest->calculateWorkDaysAffected())->toEqual(5)
        ->and($dayData->get('target_hours'))->toEqual(0)
        ->and($dayData->get('is_work_day'))->toBeFalse()
        ->and($dayData->get('vacation_days_used'))->toEqual(1)
        ->and($dayData->get('plus_minus_overtime_hours'))->toEqual(0)
        ->and($employee->fresh()->getVacationDaysBalance($monday))->toEqual(19);
});
