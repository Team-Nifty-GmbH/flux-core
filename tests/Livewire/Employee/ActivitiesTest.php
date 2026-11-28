<?php

use FluxErp\Actions\Employee\UpdateEmployee;
use FluxErp\Livewire\Employee\Activities;
use FluxErp\Livewire\Employee\Employee;
use FluxErp\Models\Employee as EmployeeModel;
use Livewire\Livewire;

test('shows the change history of the employee', function (): void {
    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'is_active' => true,
    ]);

    UpdateEmployee::make([
        'id' => $employee->getKey(),
        'lastname' => 'Musterfrau',
    ])
        ->validate()
        ->execute();

    Livewire::actingAs($this->user)
        ->test(Activities::class, ['modelId' => $employee->getKey()])
        ->assertOk()
        ->assertSet('total', 2)
        ->assertSeeInOrder(['Mustermann', 'Musterfrau']);
});

test('the employee page offers the history tab', function (): void {
    $employee = app(EmployeeModel::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Max',
        'lastname' => 'Mustermann',
        'is_active' => true,
    ]);

    Livewire::test(Employee::class, ['id' => $employee->getKey()])
        ->set('tab', 'employee.activities')
        ->assertOk()
        ->assertSeeLivewire(Activities::class);
});
