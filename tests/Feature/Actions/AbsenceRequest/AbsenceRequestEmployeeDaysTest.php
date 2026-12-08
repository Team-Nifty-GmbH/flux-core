<?php

use FluxErp\Actions\AbsenceRequest\ApproveAbsenceRequest;
use FluxErp\Actions\AbsenceRequest\CreateAbsenceRequest;
use FluxErp\Actions\AbsenceRequest\DeleteAbsenceRequest;
use FluxErp\Actions\AbsenceRequest\RejectAbsenceRequest;
use FluxErp\Actions\AbsenceRequest\RevokeAbsenceRequest;
use FluxErp\Actions\AbsenceType\CreateAbsenceType;
use FluxErp\Actions\Employee\CreateEmployee;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Models\AbsenceRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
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

    $this->vacation = CreateAbsenceType::make([
        'name' => 'Vacation',
        'code' => 'VAC',
        'color' => '#00FF00',
        'percentage_deduction' => 1.0,
        'employee_can_create' => 'yes',
        'affects_vacation' => true,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
    ])->validate()->execute();

    $this->employee = CreateEmployee::make([
        'firstname' => 'John',
        'lastname' => 'Doe',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $workTimeModel->getKey(),
    ])->validate()->execute();

    $this->approveVacation = function (Carbon $monday): int {
        $absenceRequest = CreateAbsenceRequest::make([
            'employee_id' => $this->employee->getKey(),
            'absence_type_id' => $this->vacation->getKey(),
            'state' => AbsenceRequestStateEnum::Pending->value,
            'day_part' => AbsenceRequestDayPartEnum::FullDay,
            'start_date' => $monday->toDateString(),
            'end_date' => $monday->copy()->addDay()->toDateString(),
        ])->validate()->execute();

        ApproveAbsenceRequest::make(['id' => $absenceRequest->getKey()])->validate()->execute();

        return $absenceRequest->getKey();
    };
});

test('deleting an approved vacation request gives the vacation days back', function (): void {
    $monday = now()->subMonth()->startOfWeek();
    $absenceRequestId = ($this->approveVacation)($monday);

    $start = $monday->copy()->startOfYear();
    $end = $monday->copy()->endOfYear();
    expect(bccomp($this->employee->refresh()->getUsedVacationDays($start, $end), 0))->toBe(1);

    DeleteAbsenceRequest::make(['id' => $absenceRequestId])->validate()->execute();

    expect(bccomp($this->employee->refresh()->getUsedVacationDays($start, $end), 0))->toBe(0)
        ->and($this->employee->employeeDays()->sum('vacation_days_used'))->toEqual(0);
});

test('deleting an approved future vacation request books no minus hours', function (): void {
    $monday = now()->addWeeks(2)->startOfWeek();
    $absenceRequestId = ($this->approveVacation)($monday);

    expect($this->employee->employeeDays()->whereDate('date', '>=', $monday)->exists())->toBeTrue();

    DeleteAbsenceRequest::make(['id' => $absenceRequestId])->validate()->execute();

    expect($this->employee->employeeDays()->whereDate('date', '>=', $monday)->exists())->toBeFalse()
        ->and(bccomp($this->employee->refresh()->getCurrentOvertimeBalance(), 0))->toBe(0);
});

test('withdrawing an approved future vacation request books no minus hours', function (string $action): void {
    $monday = now()->addWeeks(2)->startOfWeek();
    $absenceRequestId = ($this->approveVacation)($monday);

    expect($this->employee->employeeDays()->whereDate('date', '>=', $monday)->exists())->toBeTrue();

    $action::make(['id' => $absenceRequestId])->validate()->execute();

    expect($this->employee->employeeDays()->whereDate('date', '>=', $monday)->exists())->toBeFalse()
        ->and(bccomp($this->employee->refresh()->getCurrentOvertimeBalance(), 0))->toBe(0)
        ->and(bccomp($this->employee->getUsedVacationDays($monday->copy()->startOfYear(), $monday->copy()->endOfYear()), 0))
        ->toBe(0);
})->with([
    'revoke' => RevokeAbsenceRequest::class,
    'reject' => RejectAbsenceRequest::class,
]);

test('an approved request of an employee no longer employed is deleted with its days', function (): void {
    $monday = now()->subMonth()->startOfWeek();
    $absenceRequestId = ($this->approveVacation)($monday);

    $this->employee->update(['termination_date' => $monday->copy()->subDay()]);

    DeleteAbsenceRequest::make(['id' => $absenceRequestId])->validate()->execute();

    expect(resolve_static(AbsenceRequest::class, 'query')->whereKey($absenceRequestId)->exists())->toBeFalse()
        ->and($this->employee->employeeDays()->exists())->toBeFalse();
});

test('deleting an approved request leaves the days of an inactive or archived employee untouched', function (string $leave): void {
    $monday = now()->subMonth()->startOfWeek();
    $absenceRequestId = ($this->approveVacation)($monday);
    $vacationDaysUsed = $this->employee->employeeDays()->sum('vacation_days_used');

    match ($leave) {
        'inactive' => $this->employee->update(['is_active' => false]),
        'archived' => $this->employee->delete(),
    };

    DeleteAbsenceRequest::make(['id' => $absenceRequestId])->validate()->execute();

    expect(resolve_static(AbsenceRequest::class, 'query')->whereKey($absenceRequestId)->exists())->toBeFalse()
        ->and(bccomp($vacationDaysUsed, 0))->toBe(1)
        ->and($this->employee->employeeDays()->sum('vacation_days_used'))->toEqual($vacationDaysUsed);
})->with(['inactive', 'archived']);
