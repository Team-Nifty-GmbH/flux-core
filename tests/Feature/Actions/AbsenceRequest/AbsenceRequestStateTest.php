<?php

use FluxErp\Actions\AbsenceRequest\ApproveAbsenceRequest;
use FluxErp\Actions\AbsenceRequest\CreateAbsenceRequest;
use FluxErp\Actions\AbsenceType\CreateAbsenceType;
use FluxErp\Actions\Employee\CreateEmployee;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Models\Permission;
use FluxErp\Models\User;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Permission::findOrCreate('action.absence_request.approve', 'sanctum');
    $this->approvePermission = Permission::findOrCreate('action.absence_request.approve', 'web');

    $this->workTimeModel = CreateWorkTimeModel::make([
        'name' => 'Standard',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
        'is_active' => true,
    ])->validate()->execute();

    $this->ownEmployee = CreateEmployee::make([
        'firstname' => 'Own',
        'lastname' => 'Employee',
        'employment_date' => '2025-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
        'user_id' => $this->user->getKey(),
    ])->validate()->execute();

    $this->otherEmployee = CreateEmployee::make([
        'firstname' => 'Other',
        'lastname' => 'Employee',
        'employment_date' => '2025-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
        'user_id' => User::factory()->create(['is_active' => true])->getKey(),
    ])->validate()->execute();

    $this->makeAbsenceType = fn (string $employeeCanCreate) => CreateAbsenceType::make([
        'name' => 'Type ' . $employeeCanCreate,
        'code' => strtoupper(substr($employeeCanCreate, 0, 3)),
        'color' => '#00FF00',
        'percentage_deduction' => 1.0,
        'employee_can_create' => $employeeCanCreate,
        'affects_vacation' => false,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
    ])->validate()->execute();

    $this->requestData = fn (int $absenceTypeId, int $employeeId): array => [
        'absence_type_id' => $absenceTypeId,
        'employee_id' => $employeeId,
        'day_part' => 'full_day',
        'start_date' => '2026-07-01',
        'end_date' => '2026-07-03',
        'state' => 'approved',
    ];
});

test('a request on a type that needs approval starts pending', function (): void {
    $absenceType = ($this->makeAbsenceType)('approval_required');

    $request = CreateAbsenceRequest::make(($this->requestData)($absenceType->getKey(), $this->ownEmployee->getKey()))
        ->validate()
        ->execute();

    expect($request->state)->toBe(AbsenceRequestStateEnum::Pending);
});

test('a request on a type employees may book directly is approved', function (): void {
    $absenceType = ($this->makeAbsenceType)('yes');

    $data = ($this->requestData)($absenceType->getKey(), $this->ownEmployee->getKey());
    $data['state'] = 'pending';

    $request = CreateAbsenceRequest::make($data)->validate()->execute();

    expect($request->state)->toBe(AbsenceRequestStateEnum::Approved);
});

test('a type employees may not request is refused without the approve permission', function (): void {
    $absenceType = ($this->makeAbsenceType)('no');

    expect(fn () => CreateAbsenceRequest::make(
        ($this->requestData)($absenceType->getKey(), $this->ownEmployee->getKey())
    )->validate())->toThrow(ValidationException::class);
});

test('an approver keeps the given state for another employee', function (): void {
    $this->user->givePermissionTo($this->approvePermission);
    $absenceType = ($this->makeAbsenceType)('no');

    $request = CreateAbsenceRequest::make(($this->requestData)($absenceType->getKey(), $this->otherEmployee->getKey()))
        ->validate()
        ->execute();

    expect($request->state)->toBe(AbsenceRequestStateEnum::Approved);
});

test('an approver gets a pending request for the own employee record', function (): void {
    $this->user->givePermissionTo($this->approvePermission);
    $absenceType = ($this->makeAbsenceType)('approval_required');

    $request = CreateAbsenceRequest::make(($this->requestData)($absenceType->getKey(), $this->ownEmployee->getKey()))
        ->validate()
        ->execute();

    expect($request->state)->toBe(AbsenceRequestStateEnum::Pending);
});

test('approving needs someone other than the requesting employee', function (): void {
    $this->user->givePermissionTo($this->approvePermission);
    $absenceType = ($this->makeAbsenceType)('approval_required');

    $data = ($this->requestData)($absenceType->getKey(), $this->ownEmployee->getKey());
    $own = CreateAbsenceRequest::make($data)->validate()->execute();

    $data['employee_id'] = $this->otherEmployee->getKey();
    $data['state'] = 'pending';
    $other = CreateAbsenceRequest::make($data)->validate()->execute();

    expect(fn () => ApproveAbsenceRequest::make(['id' => $own->getKey()])->validate())
        ->toThrow(ValidationException::class)
        ->and(ApproveAbsenceRequest::make(['id' => $other->getKey()])->validate()->execute()->state)
        ->toBe(AbsenceRequestStateEnum::Approved);
});
