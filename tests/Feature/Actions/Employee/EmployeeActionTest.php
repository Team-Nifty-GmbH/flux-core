<?php

use FluxErp\Actions\Employee\CreateEmployee;
use FluxErp\Actions\Employee\DeleteEmployee;
use FluxErp\Actions\Employee\UpdateEmployee;
use FluxErp\Actions\WorkTimeModel\CreateWorkTimeModel;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDay;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use FluxErp\Models\WorkTime;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    $this->workTimeModel = CreateWorkTimeModel::make([
        'name' => 'Standard',
        'cycle_weeks' => 1,
        'weekly_hours' => 40,
        'annual_vacation_days' => 30,
        'overtime_compensation' => 'payment',
        'is_active' => true,
    ])->validate()->execute();

    $this->createEmployee = fn (array $data = []) => CreateEmployee::make(array_merge([
        'firstname' => 'Jane',
        'lastname' => 'Doe',
        'employment_date' => '2026-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
    ], $data))->validate()->execute();
});

test('create employee', function (): void {
    $employee = CreateEmployee::make([
        'firstname' => 'John',
        'lastname' => 'Doe',
        'employment_date' => '2026-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
    ])->validate()->execute();

    expect($employee)
        ->firstname->toBe('John')
        ->lastname->toBe('Doe');
});

test('create employee requires lastname', function (): void {
    CreateEmployee::assertValidationErrors([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Jane',
    ], 'lastname');

    expect(Employee::query()->where('firstname', 'Jane')->exists())->toBeFalse();
});

test('create employee without firstname employment date and work time model', function (): void {
    $employee = CreateEmployee::make([
        'lastname' => 'Doe',
        'tenant_id' => $this->dbTenant->getKey(),
        'termination_date' => '2026-06-30',
    ])->validate()->execute();

    expect($employee)
        ->firstname->toBeNull()
        ->employment_date->toBeNull()
        ->name->toBe('Doe')
        ->termination_date->toDateString()->toBe('2026-06-30')
        ->and($employee->getWorkTimeModel())->toBeNull()
        ->and($employee->isWorkDay(Carbon::parse('2026-03-02')))->toBeFalse()
        ->and($employee->getWorkHoursInPeriod(Carbon::parse('2026-03-02'), Carbon::parse('2026-03-06')))
        ->toEqual(0);
});

test('create employee requires employment date for a work time model', function (): void {
    CreateEmployee::assertValidationErrors([
        'lastname' => 'Doe',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
    ], 'employment_date');

    expect(Employee::query()->where('lastname', 'Doe')->exists())->toBeFalse();
});

test('update employee clears firstname and employment date', function (): void {
    $employee = ($this->createEmployee)(['work_time_model_id' => null]);

    $updated = UpdateEmployee::make([
        'id' => $employee->getKey(),
        'firstname' => null,
        'employment_date' => null,
    ])->validate()->execute();

    expect($updated->refresh())
        ->firstname->toBeNull()
        ->employment_date->toBeNull()
        ->name->toBe('Doe');
});

test('update employee rejects a termination date before the stored employment date', function (): void {
    $employee = ($this->createEmployee)();

    UpdateEmployee::assertValidationErrors([
        'id' => $employee->getKey(),
        'termination_date' => '2025-12-31',
    ], 'termination_date');

    expect($employee->refresh()->termination_date)->toBeNull();
});

test('update employee rejects an employment date after the stored termination date', function (): void {
    $employee = ($this->createEmployee)(['termination_date' => '2026-06-30']);

    UpdateEmployee::assertValidationErrors([
        'id' => $employee->getKey(),
        'employment_date' => '2026-07-01',
    ], 'termination_date');

    expect($employee->refresh()->employment_date->toDateString())->toBe('2026-01-01');
});

test('update employee rejects a contract date before the stored employment date', function (string $field): void {
    $employee = ($this->createEmployee)();

    UpdateEmployee::assertValidationErrors([
        'id' => $employee->getKey(),
        $field => '2025-12-31',
    ], $field);

    expect($employee->refresh()->{$field})->toBeNull();
})->with(['probation_period_until', 'fixed_term_contract_until']);

test('update employee rejects an employment date after a stored contract date', function (string $field): void {
    $employee = ($this->createEmployee)([$field => '2026-06-30']);

    UpdateEmployee::assertValidationErrors([
        'id' => $employee->getKey(),
        'employment_date' => '2026-07-01',
    ], $field);

    expect($employee->refresh()->employment_date->toDateString())->toBe('2026-01-01');
})->with(['probation_period_until', 'fixed_term_contract_until']);

test('update employee accepts a contract date after the stored employment date', function (string $field): void {
    $employee = ($this->createEmployee)();

    $updated = UpdateEmployee::make([
        'id' => $employee->getKey(),
        $field => '2026-06-30',
    ])->validate()->execute();

    expect($updated->{$field}->toDateString())->toBe('2026-06-30');
})->with(['probation_period_until', 'fixed_term_contract_until']);

test('update employee accepts a termination date after the stored employment date', function (): void {
    $employee = ($this->createEmployee)();

    $updated = UpdateEmployee::make([
        'id' => $employee->getKey(),
        'termination_date' => '2026-06-30',
    ])->validate()->execute();

    expect($updated->termination_date->toDateString())->toBe('2026-06-30');
});

test('update employee', function (): void {
    $employee = CreateEmployee::make([
        'firstname' => 'Jane',
        'lastname' => 'Smith',
        'employment_date' => '2026-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
    ])->validate()->execute();

    $updated = UpdateEmployee::make([
        'id' => $employee->getKey(),
        'firstname' => 'Janet',
    ])->validate()->execute();

    expect($updated->firstname)->toBe('Janet');
});

test('update employee links a free user and assigns its work times', function (): void {
    $user = User::factory()->create(['is_active' => true]);
    $user->tenants()->attach($this->dbTenant->getKey());
    $employee = ($this->createEmployee)();

    $workTime = WorkTime::factory()->create([
        'user_id' => $user->getKey(),
        'started_at' => now()->subDay()->setTime(8, 0),
        'ended_at' => now()->subDay()->setTime(16, 0),
    ]);

    $linked = UpdateEmployee::make([
        'id' => $employee->getKey(),
        'user_id' => $user->getKey(),
    ])->validate()->execute();

    expect($linked->user_id)->toBe($user->getKey())
        ->and($workTime->refresh()->employee_id)->toBe($employee->getKey());
});

test('update employee links a user without any tenant', function (): void {
    $user = User::factory()->create(['is_active' => true]);
    $employee = ($this->createEmployee)();

    $linked = UpdateEmployee::make([
        'id' => $employee->getKey(),
        'user_id' => $user->getKey(),
    ])->validate()->execute();

    expect($linked->user_id)->toBe($user->getKey());
});

test('update employee keeps its own user when saved again', function (): void {
    $user = User::factory()->create(['is_active' => true]);
    $user->tenants()->attach($this->dbTenant->getKey());
    $employee = ($this->createEmployee)(['user_id' => $user->getKey()]);

    $resaved = UpdateEmployee::make([
        'id' => $employee->getKey(),
        'user_id' => $user->getKey(),
        'firstname' => 'Still',
    ])->validate()->execute();

    expect($resaved->user_id)->toBe($user->getKey());
});

test('update employee releases the work times of an unlinked user', function (): void {
    $user = User::factory()->create(['is_active' => true]);
    $user->tenants()->attach($this->dbTenant->getKey());
    $employee = ($this->createEmployee)(['user_id' => $user->getKey()]);

    $workTime = WorkTime::factory()->create([
        'user_id' => $user->getKey(),
        'employee_id' => $employee->getKey(),
        'started_at' => now()->subDay()->setTime(8, 0),
        'ended_at' => now()->subDay()->setTime(16, 0),
    ]);
    $ownWorkTime = WorkTime::factory()->create([
        'employee_id' => $employee->getKey(),
        'started_at' => now()->subDay()->setTime(8, 0),
        'ended_at' => now()->subDay()->setTime(16, 0),
    ]);
    WorkTime::query()->whereKey($ownWorkTime->getKey())->update(['user_id' => null, 'employee_id' => $employee->getKey()]);

    UpdateEmployee::make([
        'id' => $employee->getKey(),
        'user_id' => null,
    ])->validate()->execute();

    expect($workTime->refresh()->employee_id)->toBeNull()
        ->and($ownWorkTime->refresh()->employee_id)->toBe($employee->getKey());
});

test('update employee closes the affected days again when the user changes', function (): void {
    $oldUser = User::factory()->create(['is_active' => true]);
    $newUser = User::factory()->create(['is_active' => true]);
    $employee = ($this->createEmployee)(['user_id' => $oldUser->getKey()]);
    $day = now()->subDay()->startOfDay();

    WorkTime::factory()->create([
        'user_id' => $oldUser->getKey(),
        'employee_id' => $employee->getKey(),
        'is_daily_work_time' => true,
        'is_locked' => true,
        'is_pause' => false,
        'started_at' => $day->copy()->setTime(8, 0),
        'ended_at' => $day->copy()->setTime(16, 0),
    ]);
    WorkTime::factory()->create([
        'user_id' => $newUser->getKey(),
        'is_daily_work_time' => true,
        'is_locked' => true,
        'is_pause' => false,
        'started_at' => $day->copy()->setTime(9, 0),
        'ended_at' => $day->copy()->setTime(13, 0),
    ]);

    expect(EmployeeDay::query()->where('employee_id', $employee->getKey())->sole()->actual_hours)
        ->toBe('8.00');

    UpdateEmployee::make([
        'id' => $employee->getKey(),
        'user_id' => $newUser->getKey(),
    ])->validate()->execute();

    expect(EmployeeDay::query()->where('employee_id', $employee->getKey())->sole()->actual_hours)
        ->toBe('4.00');
});

test('update employee refuses a user linked to another employee', function (): void {
    $user = User::factory()->create(['is_active' => true]);
    $user->tenants()->attach($this->dbTenant->getKey());
    ($this->createEmployee)(['user_id' => $user->getKey()]);
    $employee = ($this->createEmployee)();

    UpdateEmployee::assertValidationErrors([
        'id' => $employee->getKey(),
        'user_id' => $user->getKey(),
    ], ['user_id']);
});

test('update employee refuses an inactive user', function (): void {
    $user = User::factory()->create(['is_active' => false]);
    $user->tenants()->attach($this->dbTenant->getKey());
    $employee = ($this->createEmployee)();

    UpdateEmployee::assertValidationErrors([
        'id' => $employee->getKey(),
        'user_id' => $user->getKey(),
    ], ['user_id']);
});

test('update employee refuses a user of another tenant', function (): void {
    $user = User::factory()->create(['is_active' => true]);
    $user->tenants()->attach(Tenant::factory()->create()->getKey());
    $employee = ($this->createEmployee)();

    UpdateEmployee::assertValidationErrors([
        'id' => $employee->getKey(),
        'user_id' => $user->getKey(),
    ], ['user_id']);
});

test('update employee moves it to another tenant', function (): void {
    $employee = ($this->createEmployee)();
    $tenant = Tenant::factory()->create();

    $updated = UpdateEmployee::make([
        'id' => $employee->getKey(),
        'tenant_id' => $tenant->getKey(),
    ])->validate()->execute();

    expect($updated->tenant_id)->toBe($tenant->getKey());
});

test('update employee refuses a tenant its linked user does not belong to', function (): void {
    $user = User::factory()->create(['is_active' => true]);
    $user->tenants()->attach($this->dbTenant->getKey());
    $employee = ($this->createEmployee)(['user_id' => $user->getKey()]);
    $tenant = Tenant::factory()->create();

    UpdateEmployee::assertValidationErrors([
        'id' => $employee->getKey(),
        'tenant_id' => $tenant->getKey(),
    ], 'user_id');

    expect($employee->refresh()->tenant_id)->toBe($this->dbTenant->getKey());

    $user->tenants()->attach($tenant->getKey());

    $updated = UpdateEmployee::make([
        'id' => $employee->getKey(),
        'tenant_id' => $tenant->getKey(),
    ])->validate()->execute();

    expect($updated)
        ->tenant_id->toBe($tenant->getKey())
        ->user_id->toBe($user->getKey());
});

test('deleting an employee frees its user and keeps the work times with it', function (): void {
    $user = User::factory()->create(['is_active' => true]);
    $user->tenants()->attach($this->dbTenant->getKey());
    $employee = ($this->createEmployee)(['user_id' => $user->getKey()]);

    $workTime = WorkTime::factory()->create([
        'user_id' => $user->getKey(),
        'employee_id' => $employee->getKey(),
        'started_at' => now()->subDay()->setTime(8, 0),
        'ended_at' => now()->subDay()->setTime(16, 0),
    ]);

    DeleteEmployee::make(['id' => $employee->getKey()])->validate()->execute();

    expect($employee->refresh()->user_id)->toBeNull()
        ->and($workTime->refresh()->employee_id)->toBe($employee->getKey());

    $other = ($this->createEmployee)(['user_id' => $user->getKey()]);

    expect($other->user_id)->toBe($user->getKey());
});

test('delete employee', function (): void {
    $employee = CreateEmployee::make([
        'firstname' => 'Temp',
        'lastname' => 'Worker',
        'employment_date' => '2026-01-01',
        'tenant_id' => $this->dbTenant->getKey(),
        'work_time_model_id' => $this->workTimeModel->getKey(),
    ])->validate()->execute();

    expect(DeleteEmployee::make(['id' => $employee->getKey()])
        ->validate()->execute())->toBeTrue();
});

test('update employee reports every date before the employment date at once', function (): void {
    $employee = ($this->createEmployee)([
        'termination_date' => '2026-06-30',
        'probation_period_until' => '2026-03-31',
        'fixed_term_contract_until' => '2026-12-31',
    ]);

    UpdateEmployee::assertValidationErrors([
        'id' => $employee->getKey(),
        'employment_date' => '2026-07-01',
    ], ['termination_date', 'probation_period_until']);

    expect($employee->refresh()->employment_date->toDateString())->toBe('2026-01-01');
});
