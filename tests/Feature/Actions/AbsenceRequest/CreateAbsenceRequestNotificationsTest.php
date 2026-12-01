<?php

use FluxErp\Actions\AbsenceRequest\CreateAbsenceRequest;
use FluxErp\Actions\AbsenceType\CreateAbsenceType;
use FluxErp\Actions\Employee\CreateEmployee;
use FluxErp\Actions\EmployeeDepartment\CreateEmployeeDepartment;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Enums\AbsenceRequestDayPartEnum;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use FluxErp\Notifications\AbsenceRequest\AbsenceRequestCreatedNotification;
use FluxErp\Notifications\AbsenceRequest\AbsenceRequestSubstituteAssignedNotification;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();

    $this->wtm = CreateWorkTimeModel::make([
        'name' => 'Standard',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
        'is_active' => true,
    ])->validate()->execute();

    $this->absenceType = CreateAbsenceType::make([
        'name' => 'Other Leave',
        'code' => 'OTH',
        'color' => '#FF0000',
        'percentage_deduction' => 1.0,
        'employee_can_create' => 'yes',
        'affects_vacation' => false,
        'affects_overtime' => false,
        'affects_sick_leave' => false,
    ])->validate()->execute();

    $this->createEmployee = fn (array $attributes = [], ?User $user = null, ?int $tenantId = null) => CreateEmployee::make(
        array_merge([
            'firstname' => 'Test',
            'lastname' => 'Employee',
            'employment_date' => '2020-01-01',
            'tenant_id' => $tenantId ?? $this->dbTenant->getKey(),
            'work_time_model_id' => $this->wtm->getKey(),
            'user_id' => $user?->getKey(),
        ], $attributes)
    )
        ->validate()
        ->execute();

    $this->createUser = function (?int $tenantId = null): User {
        $user = User::factory()->create(['is_active' => true]);
        $user->tenants()->attach($tenantId ?? $this->dbTenant->getKey());

        return $user;
    };

    $this->requestAbsence = fn (int $employeeId, array $attributes = []) => CreateAbsenceRequest::make(
        array_merge([
            'employee_id' => $employeeId,
            'absence_type_id' => $this->absenceType->getKey(),
            'state' => AbsenceRequestStateEnum::Pending->value,
            'day_part' => AbsenceRequestDayPartEnum::FullDay,
            'start_date' => now()->addDays(7)->toDateString(),
            'end_date' => now()->addDays(8)->toDateString(),
        ], $attributes)
    )
        ->checkPermission()
        ->validate()
        ->execute();
});

test('creating notifies the department manager', function (): void {
    $managerUser = User::factory()->create(['is_active' => true]);
    $managerUser->tenants()->attach($this->dbTenant->getKey());
    $manager = CreateEmployee::make([
        'firstname' => 'Manager',
        'lastname' => 'One',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'user_id' => $managerUser->getKey(),
    ])->validate()->execute();

    $department = CreateEmployeeDepartment::make([
        'name' => 'Test Department',
        'manager_employee_id' => $manager->getKey(),
    ])->validate()->execute();

    $employee = CreateEmployee::make([
        'firstname' => 'John',
        'lastname' => 'Doe',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'employee_department_id' => $department->getKey(),
    ])->validate()->execute();

    CreateAbsenceRequest::make([
        'employee_id' => $employee->getKey(),
        'absence_type_id' => $this->absenceType->getKey(),
        'state' => AbsenceRequestStateEnum::Pending->value,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => now()->addDays(7)->toDateString(),
        'end_date' => now()->addDays(8)->toDateString(),
    ])->checkPermission()->validate()->execute();

    Notification::assertSentTo($managerUser, AbsenceRequestCreatedNotification::class);
});

test('creating notifies each initial substitute', function (): void {
    $employee = CreateEmployee::make([
        'firstname' => 'Jane',
        'lastname' => 'Smith',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
    ])->validate()->execute();

    $substituteUser = User::factory()->create(['is_active' => true]);

    $substituteUser->tenants()->attach($this->dbTenant->getKey());
    $substitute = CreateEmployee::make([
        'firstname' => 'Sub',
        'lastname' => 'Stitute',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'user_id' => $substituteUser->getKey(),
    ])->validate()->execute();

    CreateAbsenceRequest::make([
        'employee_id' => $employee->getKey(),
        'absence_type_id' => $this->absenceType->getKey(),
        'state' => AbsenceRequestStateEnum::Pending->value,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => now()->addDays(7)->toDateString(),
        'end_date' => now()->addDays(8)->toDateString(),
        'substitutes' => [$substitute->getKey()],
    ])->checkPermission()->validate()->execute();

    Notification::assertSentTo($substituteUser, AbsenceRequestSubstituteAssignedNotification::class);
});

test('creating does not notify a manager who has no user', function (): void {
    $manager = CreateEmployee::make([
        'firstname' => 'No',
        'lastname' => 'User',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
    ])->validate()->execute();

    $department = CreateEmployeeDepartment::make([
        'name' => 'Userless Dept',
        'manager_employee_id' => $manager->getKey(),
    ])->validate()->execute();

    $employee = CreateEmployee::make([
        'firstname' => 'Emp',
        'lastname' => 'Loyee',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'employee_department_id' => $department->getKey(),
    ])->validate()->execute();

    CreateAbsenceRequest::make([
        'employee_id' => $employee->getKey(),
        'absence_type_id' => $this->absenceType->getKey(),
        'state' => AbsenceRequestStateEnum::Pending->value,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => now()->addDays(7)->toDateString(),
        'end_date' => now()->addDays(8)->toDateString(),
    ])->checkPermission()->validate()->execute();

    Notification::assertNothingSent();
});

test('creating does not notify the auth user even if they are the manager', function (): void {
    $managerUser = User::factory()->create(['is_active' => true]);
    $managerUser->tenants()->attach($this->dbTenant->getKey());
    $manager = CreateEmployee::make([
        'firstname' => 'Self',
        'lastname' => 'Manager',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'user_id' => $managerUser->getKey(),
    ])->validate()->execute();

    $department = CreateEmployeeDepartment::make([
        'name' => 'Self Managed Dept',
        'manager_employee_id' => $manager->getKey(),
    ])->validate()->execute();

    $employee = CreateEmployee::make([
        'firstname' => 'Team',
        'lastname' => 'Member',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'employee_department_id' => $department->getKey(),
    ])->validate()->execute();

    $this->actingAs($managerUser);

    CreateAbsenceRequest::make([
        'employee_id' => $employee->getKey(),
        'absence_type_id' => $this->absenceType->getKey(),
        'state' => AbsenceRequestStateEnum::Pending->value,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => now()->addDays(7)->toDateString(),
        'end_date' => now()->addDays(8)->toDateString(),
    ])->checkPermission()->validate()->execute();

    Notification::assertNotSentTo($managerUser, AbsenceRequestCreatedNotification::class);
});

test('creating notifies the supervisor instead of the department manager', function (): void {
    $managerUser = User::factory()->create(['is_active' => true]);
    $managerUser->tenants()->attach($this->dbTenant->getKey());
    $manager = CreateEmployee::make([
        'firstname' => 'Department',
        'lastname' => 'Manager',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'user_id' => $managerUser->getKey(),
    ])->validate()->execute();

    $department = CreateEmployeeDepartment::make([
        'name' => 'Supervised Dept',
        'manager_employee_id' => $manager->getKey(),
    ])->validate()->execute();

    $supervisorUser = User::factory()->create(['is_active' => true]);
    $supervisorUser->tenants()->attach($this->dbTenant->getKey());
    $supervisor = CreateEmployee::make([
        'firstname' => 'Direct',
        'lastname' => 'Supervisor',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'user_id' => $supervisorUser->getKey(),
    ])->validate()->execute();

    $employee = CreateEmployee::make([
        'firstname' => 'Team',
        'lastname' => 'Member',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'employee_department_id' => $department->getKey(),
        'supervisor_id' => $supervisor->getKey(),
    ])->validate()->execute();

    CreateAbsenceRequest::make([
        'employee_id' => $employee->getKey(),
        'absence_type_id' => $this->absenceType->getKey(),
        'state' => AbsenceRequestStateEnum::Pending->value,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => now()->addDays(7)->toDateString(),
        'end_date' => now()->addDays(8)->toDateString(),
    ])->checkPermission()->validate()->execute();

    Notification::assertSentTo($supervisorUser, AbsenceRequestCreatedNotification::class);
    Notification::assertNotSentTo($managerUser, AbsenceRequestCreatedNotification::class);
});

test('creating falls back to the department manager when the supervisor has no user', function (): void {
    $managerUser = User::factory()->create(['is_active' => true]);
    $managerUser->tenants()->attach($this->dbTenant->getKey());
    $manager = CreateEmployee::make([
        'firstname' => 'Department',
        'lastname' => 'Manager',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'user_id' => $managerUser->getKey(),
    ])->validate()->execute();

    $department = CreateEmployeeDepartment::make([
        'name' => 'Fallback Dept',
        'manager_employee_id' => $manager->getKey(),
    ])->validate()->execute();

    $supervisor = CreateEmployee::make([
        'firstname' => 'Userless',
        'lastname' => 'Supervisor',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
    ])->validate()->execute();

    $employee = CreateEmployee::make([
        'firstname' => 'Team',
        'lastname' => 'Member',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'employee_department_id' => $department->getKey(),
        'supervisor_id' => $supervisor->getKey(),
    ])->validate()->execute();

    CreateAbsenceRequest::make([
        'employee_id' => $employee->getKey(),
        'absence_type_id' => $this->absenceType->getKey(),
        'state' => AbsenceRequestStateEnum::Pending->value,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => now()->addDays(7)->toDateString(),
        'end_date' => now()->addDays(8)->toDateString(),
    ])->checkPermission()->validate()->execute();

    Notification::assertSentTo($managerUser, AbsenceRequestCreatedNotification::class);
});

test('the department manager is notified when the supervisor files the request', function (): void {
    $managerUser = User::factory()->create(['is_active' => true]);
    $managerUser->tenants()->attach($this->dbTenant->getKey());
    $manager = CreateEmployee::make([
        'firstname' => 'Department',
        'lastname' => 'Manager',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'user_id' => $managerUser->getKey(),
    ])->validate()->execute();

    $department = CreateEmployeeDepartment::make([
        'name' => 'Acting Supervisor Dept',
        'manager_employee_id' => $manager->getKey(),
    ])->validate()->execute();

    $supervisorUser = User::factory()->create(['is_active' => true]);
    $supervisorUser->tenants()->attach($this->dbTenant->getKey());
    $supervisor = CreateEmployee::make([
        'firstname' => 'Direct',
        'lastname' => 'Supervisor',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'user_id' => $supervisorUser->getKey(),
    ])->validate()->execute();

    $employee = CreateEmployee::make([
        'firstname' => 'Team',
        'lastname' => 'Member',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'employee_department_id' => $department->getKey(),
        'supervisor_id' => $supervisor->getKey(),
    ])->validate()->execute();

    $this->actingAs($supervisorUser);

    CreateAbsenceRequest::make([
        'employee_id' => $employee->getKey(),
        'absence_type_id' => $this->absenceType->getKey(),
        'state' => AbsenceRequestStateEnum::Pending->value,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => now()->addDays(7)->toDateString(),
        'end_date' => now()->addDays(8)->toDateString(),
    ])->checkPermission()->validate()->execute();

    Notification::assertSentTo($managerUser, AbsenceRequestCreatedNotification::class);
    Notification::assertNotSentTo($supervisorUser, AbsenceRequestCreatedNotification::class);
});

test('an inactive supervisor user is skipped in favour of the department manager', function (): void {
    $managerUser = User::factory()->create(['is_active' => true]);
    $managerUser->tenants()->attach($this->dbTenant->getKey());
    $manager = CreateEmployee::make([
        'firstname' => 'Department',
        'lastname' => 'Manager',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'user_id' => $managerUser->getKey(),
    ])->validate()->execute();

    $department = CreateEmployeeDepartment::make([
        'name' => 'Inactive Supervisor Dept',
        'manager_employee_id' => $manager->getKey(),
    ])->validate()->execute();

    $supervisorUser = User::factory()->create(['is_active' => true]);
    $supervisorUser->tenants()->attach($this->dbTenant->getKey());
    $supervisor = CreateEmployee::make([
        'firstname' => 'Former',
        'lastname' => 'Supervisor',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'user_id' => $supervisorUser->getKey(),
    ])->validate()->execute();

    $supervisorUser->update(['is_active' => false]);

    $employee = CreateEmployee::make([
        'firstname' => 'Team',
        'lastname' => 'Member',
        'employment_date' => '2020-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->wtm->getKey(),
        'employee_department_id' => $department->getKey(),
        'supervisor_id' => $supervisor->getKey(),
    ])->validate()->execute();

    CreateAbsenceRequest::make([
        'employee_id' => $employee->getKey(),
        'absence_type_id' => $this->absenceType->getKey(),
        'state' => AbsenceRequestStateEnum::Pending->value,
        'day_part' => AbsenceRequestDayPartEnum::FullDay,
        'start_date' => now()->addDays(7)->toDateString(),
        'end_date' => now()->addDays(8)->toDateString(),
    ])->checkPermission()->validate()->execute();

    Notification::assertSentTo($managerUser, AbsenceRequestCreatedNotification::class);
    Notification::assertNotSentTo($supervisorUser, AbsenceRequestCreatedNotification::class);
});

test('a supervisor in another tenant than the acting user is notified', function (): void {
    $foreignTenant = Tenant::factory()->create();
    $supervisorUser = ($this->createUser)($foreignTenant->getKey());
    $supervisor = ($this->createEmployee)([], $supervisorUser, $foreignTenant->getKey());
    $employee = ($this->createEmployee)(['supervisor_id' => $supervisor->getKey()]);

    $this->user->tenants()->syncWithoutDetaching([$this->dbTenant->getKey()]);
    Context::forget('user_tenant_ids');
    $this->actingAs($this->user, 'web');

    ($this->requestAbsence)($employee->getKey());

    Notification::assertSentTo($supervisorUser, AbsenceRequestCreatedNotification::class);
});

test('an inactive supervisor employee is skipped in favour of the department manager', function (): void {
    $managerUser = ($this->createUser)();
    $manager = ($this->createEmployee)([], $managerUser);
    $department = CreateEmployeeDepartment::make([
        'name' => 'Inactive Supervisor Employee Dept',
        'manager_employee_id' => $manager->getKey(),
    ])
        ->validate()
        ->execute();

    $supervisorUser = ($this->createUser)();
    $supervisor = ($this->createEmployee)([], $supervisorUser);
    $supervisor->update(['is_active' => false]);

    $employee = ($this->createEmployee)([
        'employee_department_id' => $department->getKey(),
        'supervisor_id' => $supervisor->getKey(),
    ]);

    ($this->requestAbsence)($employee->getKey());

    Notification::assertSentTo($managerUser, AbsenceRequestCreatedNotification::class);
    Notification::assertNotSentTo($supervisorUser, AbsenceRequestCreatedNotification::class);
});

test('the user of the requesting employee is not notified as approver', function (): void {
    $employeeUser = ($this->createUser)();
    $employee = ($this->createEmployee)([], $employeeUser);
    $department = CreateEmployeeDepartment::make([
        'name' => 'Own Dept',
        'manager_employee_id' => $employee->getKey(),
    ])
        ->validate()
        ->execute();
    $employee->update(['employee_department_id' => $department->getKey()]);

    ($this->requestAbsence)($employee->getKey());

    Notification::assertNotSentTo($employeeUser, AbsenceRequestCreatedNotification::class);
});

test('an initial substitute whose user is inactive is not notified', function (): void {
    $employee = ($this->createEmployee)();
    $substituteUser = ($this->createUser)();
    $substitute = ($this->createEmployee)([], $substituteUser);
    $substituteUser->update(['is_active' => false]);

    ($this->requestAbsence)($employee->getKey(), ['substitutes' => [$substitute->getKey()]]);

    Notification::assertNotSentTo($substituteUser, AbsenceRequestSubstituteAssignedNotification::class);
});

test('nothing is sent when neither supervisor nor department manager is suitable', function (): void {
    $managerUser = ($this->createUser)();
    $manager = ($this->createEmployee)([], $managerUser);
    $department = CreateEmployeeDepartment::make([
        'name' => 'Unsuitable Dept',
        'manager_employee_id' => $manager->getKey(),
    ])
        ->validate()
        ->execute();
    $managerUser->update(['is_active' => false]);

    $supervisorUser = ($this->createUser)();
    $supervisor = ($this->createEmployee)([], $supervisorUser);
    $supervisor->update(['is_active' => false]);

    $employee = ($this->createEmployee)([
        'employee_department_id' => $department->getKey(),
        'supervisor_id' => $supervisor->getKey(),
    ]);

    ($this->requestAbsence)($employee->getKey());

    Notification::assertNothingSent();
});

test('an inactive department manager without a supervisor is not notified', function (): void {
    $managerUser = ($this->createUser)();
    $manager = ($this->createEmployee)([], $managerUser);
    $department = CreateEmployeeDepartment::make([
        'name' => 'Inactive Manager Dept',
        'manager_employee_id' => $manager->getKey(),
    ])
        ->validate()
        ->execute();
    $manager->update(['is_active' => false]);

    $employee = ($this->createEmployee)(['employee_department_id' => $department->getKey()]);

    ($this->requestAbsence)($employee->getKey());

    Notification::assertNothingSent();
});
