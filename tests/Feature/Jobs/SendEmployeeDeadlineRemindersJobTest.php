<?php

use FluxErp\Actions\Employee\UpdateEmployee;
use FluxErp\Jobs\SendEmployeeDeadlineRemindersJob;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDepartment;
use FluxErp\Models\Permission;
use FluxErp\Models\Tenant;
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
        fn (EmployeeDeadlineNotification $notification): bool => $notification->employee
            ->is($employee)
            && $notification->field === $field
            && $notification->employee->getRelations() === []
    );
})
    ->with([
        'probation_period_until',
        'fixed_term_contract_until',
        'work_permit_until',
        'residence_permit_until',
    ]);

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

test('a deadline within the next 30 days is reminded once', function (int $days): void {
    app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'supervisor_id' => $this->supervisor->getKey(),
        'probation_period_until' => now()->addDays($days)->toDateString(),
    ]);

    (new SendEmployeeDeadlineRemindersJob())->handle();
    (new SendEmployeeDeadlineRemindersJob())->handle();

    Notification::assertSentToTimes($this->supervisorUser, EmployeeDeadlineNotification::class, 1);
})
    ->with(['on the day' => 30, 'missed day' => 29, 'entered late' => 10, 'today' => 0]);

test('no reminder for an employee leaving before the deadline or an inactive one', function (): void {
    app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Leaving',
        'lastname' => 'Early',
        'supervisor_id' => $this->supervisor->getKey(),
        'termination_date' => now()->addDays(20)->toDateString(),
        'probation_period_until' => now()->addDays(30)->toDateString(),
    ]);
    app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Not',
        'lastname' => 'Active',
        'supervisor_id' => $this->supervisor->getKey(),
        'is_active' => false,
        'work_permit_until' => now()->addDays(30)->toDateString(),
    ]);

    (new SendEmployeeDeadlineRemindersJob())->handle();

    Notification::assertNothingSent();
});

test('a changed deadline is reminded again', function (): void {
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'supervisor_id' => $this->supervisor->getKey(),
        'fixed_term_contract_until' => now()->addDays(30)->toDateString(),
    ]);

    (new SendEmployeeDeadlineRemindersJob())->handle();

    $employee->update([
        'fixed_term_contract_until' => now()
            ->addDays(25)
            ->toDateString(),
    ]);

    (new SendEmployeeDeadlineRemindersJob())->handle();

    Notification::assertSentToTimes($this->supervisorUser, EmployeeDeadlineNotification::class, 2);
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

test('a reminder that could not be sent is not marked as sent', function (): void {
    app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'supervisor_id' => $this->supervisor->getKey(),
        'probation_period_until' => now()->addDays(30)->toDateString(),
    ]);
    Notification::swap(new class() extends Illuminate\Support\Testing\Fakes\NotificationFake
    {
        public function send($notifiables, $notification): void
        {
            throw new RuntimeException('queue unavailable');
        }
    });

    expect(fn () => (new SendEmployeeDeadlineRemindersJob())->handle())
        ->toThrow(RuntimeException::class)
        ->and(
            Illuminate\Support\Facades\DB::table('employee_deadline_reminders')
                ->count()
        )
        ->toBe(0);
});

test('without a supervisor or manager the users who may update employees are reminded', function (): void {
    $hrUser = User::factory()->create(['is_active' => true]);
    $hrUser->givePermissionTo(Permission::findOrCreate('action.' . UpdateEmployee::name(), 'web'));

    app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'work_permit_until' => now()->addDays(10)->toDateString(),
    ]);

    (new SendEmployeeDeadlineRemindersJob())->handle();

    Notification::assertSentTo($hrUser, EmployeeDeadlineNotification::class);
});

test('users of another tenant are not reminded', function (): void {
    $permission = Permission::findOrCreate('action.' . UpdateEmployee::name(), 'web');
    $foreignUser = User::factory()->create(['is_active' => true]);
    $foreignUser->givePermissionTo($permission);
    $foreignUser->tenants()->sync([Tenant::factory()->create()->getKey()]);
    $ownUser = User::factory()->create(['is_active' => true]);
    $ownUser->givePermissionTo($permission);
    $ownUser->tenants()->sync([$this->dbTenant->getKey()]);

    app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'work_permit_until' => now()->addDays(10)->toDateString(),
    ]);

    (new SendEmployeeDeadlineRemindersJob())->handle();

    Notification::assertSentTo($ownUser, EmployeeDeadlineNotification::class);
    Notification::assertNotSentTo($foreignUser, EmployeeDeadlineNotification::class);
});
