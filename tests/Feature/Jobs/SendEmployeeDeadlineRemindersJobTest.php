<?php

use FluxErp\Jobs\SendEmployeeDeadlineRemindersJob;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDepartment;
use FluxErp\Models\User;
use FluxErp\Notifications\Employee\EmployeeDeadlineNotification;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    Notification::fake();

    $this->supervisorUser = User::factory()->create(['is_active' => true]);
    $this->supervisor = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Super',
        'lastname' => 'Visor',
        'user_id' => $this->supervisorUser->getKey(),
    ]);
});

test('the supervisor is reminded 30 days before each deadline', function (string $field): void {
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'supervisor_id' => $this->supervisor->getKey(),
        $field => now()->addDays(30)->toDateString(),
    ]);

    (new SendEmployeeDeadlineRemindersJob())->handle();

    Notification::assertSentTo(
        $this->supervisorUser,
        EmployeeDeadlineNotification::class,
        fn (EmployeeDeadlineNotification $notification): bool => $notification->employee->is($employee)
            && $notification->field === $field
    );
})
    ->with(['probation_period_until', 'fixed_term_contract_until', 'work_permit_until', 'residence_permit_until']);

test('no reminder on other days or for employees who already left', function (): void {
    app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Later',
        'lastname' => 'Deadline',
        'supervisor_id' => $this->supervisor->getKey(),
        'probation_period_until' => now()->addDays(31)->toDateString(),
    ]);
    app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Already',
        'lastname' => 'Left',
        'supervisor_id' => $this->supervisor->getKey(),
        'termination_date' => now()->subDay()->toDateString(),
        'residence_permit_until' => now()->addDays(30)->toDateString(),
    ]);

    (new SendEmployeeDeadlineRemindersJob())->handle();

    Notification::assertNothingSent();
});

test('without a supervisor the department manager is reminded', function (): void {
    $department = app(EmployeeDepartment::class)->create([
        'name' => 'Sales',
        'manager_employee_id' => $this->supervisor->getKey(),
    ]);
    app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'employee_department_id' => $department->getKey(),
        'fixed_term_contract_until' => now()->addDays(30)->toDateString(),
    ]);

    (new SendEmployeeDeadlineRemindersJob())->handle();

    Notification::assertSentTo($this->supervisorUser, EmployeeDeadlineNotification::class);
});

test('the reminder names employee, deadline and date', function (): void {
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'probation_period_until' => '2026-12-28',
    ]);

    $payload = EmployeeDeadlineNotification::make($employee, 'probation_period_until')
        ->toArray($this->supervisorUser);

    expect($payload['title'])->toContain($employee->name)
        ->and($payload['title'])->toContain(__('Probation Period Until'))
        ->and($payload['description'])->toContain('2026-12-28');
});

test('an inactive supervisor user is skipped for the department manager', function (): void {
    $managerUser = User::factory()->create(['is_active' => true]);
    $manager = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Department',
        'lastname' => 'Manager',
        'user_id' => $managerUser->getKey(),
    ]);
    $department = app(EmployeeDepartment::class)->create([
        'name' => 'Sales',
        'manager_employee_id' => $manager->getKey(),
    ]);
    $this->supervisorUser->update(['is_active' => false]);

    app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'supervisor_id' => $this->supervisor->getKey(),
        'employee_department_id' => $department->getKey(),
        'probation_period_until' => now()->addDays(30)->toDateString(),
    ]);

    (new SendEmployeeDeadlineRemindersJob())->handle();

    Notification::assertSentTo($managerUser, EmployeeDeadlineNotification::class);
    Notification::assertNotSentTo($this->supervisorUser, EmployeeDeadlineNotification::class);
});
