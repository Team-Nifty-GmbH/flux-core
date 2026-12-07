<?php

use FluxErp\Actions\AbsenceRequest\ApproveAbsenceRequest;
use FluxErp\Actions\AbsenceRequest\CreateAbsenceRequest;
use FluxErp\Actions\AbsenceRequest\DeleteAbsenceRequest;
use FluxErp\Actions\AbsenceType\CreateAbsenceType;
use FluxErp\Actions\Employee\CreateEmployee;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use Illuminate\Support\Facades\Notification;

test('deleting an approved vacation request gives the vacation days back', function (): void {
    Notification::fake();

    $workTimeModel = CreateWorkTimeModel::make([
        'name' => 'Standard',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
        'is_active' => true,
    ])->validate()->execute();

    $vacation = CreateAbsenceType::make([
        'name' => 'Vacation',
        'code' => 'VAC',
        'color' => '#00FF00',
        'percentage_deduction' => 1.0,
        'employee_can_create' => 'yes',
        'affects_vacation' => true,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
    ])->validate()->execute();

    $employee = CreateEmployee::make([
        'firstname' => 'John',
        'lastname' => 'Doe',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
    ])->validate()->execute();

    $monday = now()->startOfYear()->addMonths(6)->startOfWeek();

    $absenceRequest = CreateAbsenceRequest::make([
        'employee_id' => $employee->getKey(),
        'absence_type_id' => $vacation->getKey(),
        'state' => AbsenceRequestStateEnum::Pending->value,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => $monday->toDateString(),
        'end_date' => $monday->copy()->addDay()->toDateString(),
    ])->validate()->execute();

    ApproveAbsenceRequest::make(['id' => $absenceRequest->getKey()])->validate()->execute();

    $start = $monday->copy()->startOfYear();
    $end = $monday->copy()->endOfYear();
    expect(bccomp($employee->refresh()->getUsedVacationDays($start, $end), 0))->toBe(1);

    DeleteAbsenceRequest::make(['id' => $absenceRequest->getKey()])->validate()->execute();

    expect(bccomp($employee->refresh()->getUsedVacationDays($start, $end), 0))->toBe(0)
        ->and($employee->employeeDays()->sum('vacation_days_used'))->toEqual(0);
});
