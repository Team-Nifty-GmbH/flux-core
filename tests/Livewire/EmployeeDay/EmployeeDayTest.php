<?php

use FluxErp\Livewire\EmployeeDay\EmployeeDay;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDay as EmployeeDayModel;
use Livewire\Livewire;

test('renders successfully', function (): void {
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    $employeeDay = app(EmployeeDayModel::class)->create([
        'employee_id' => $employee->getKey(),
        'date' => now(),
        'is_work_day' => true,
        'is_holiday' => false,
    ]);

    Livewire::test(EmployeeDay::class, ['id' => $employeeDay->getKey()])
        ->assertOk();
});

test('shows the automatically deducted break', function (): void {
    $employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    $employeeDay = app(EmployeeDayModel::class)->create([
        'employee_id' => $employee->getKey(),
        'date' => now(),
        'automatic_break_minutes' => 30,
        'is_work_day' => true,
        'is_holiday' => false,
    ]);
    $withoutDeduction = app(EmployeeDayModel::class)->create([
        'employee_id' => $employee->getKey(),
        'date' => now()->subDay(),
        'is_work_day' => true,
        'is_holiday' => false,
    ]);

    Livewire::test(EmployeeDay::class, ['id' => $employeeDay->getKey()])
        ->assertSet('employeeDayForm.automatic_break_minutes', 30.0)
        ->assertSee(__('Automatically Deducted Break'));

    Livewire::test(EmployeeDay::class, ['id' => $withoutDeduction->getKey()])
        ->assertDontSee(__('Automatically Deducted Break'));
});
