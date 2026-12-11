<?php

use FluxErp\Enums\OvertimeCompensationEnum;
use FluxErp\Enums\SalaryTypeEnum;
use FluxErp\Livewire\Widgets\HumanResources\PersonnelCostsBox;
use FluxErp\Livewire\Widgets\HumanResources\PersonnelCostsByDepartmentChart;
use FluxErp\Livewire\Widgets\HumanResources\PersonnelCostsPerEmployeeWidget;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDepartment;
use FluxErp\Models\Permission;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Models\WorkTimeModel;
use Illuminate\Support\Number;
use Livewire\Livewire;

beforeEach(function (): void {
    $workTimeModel = app(WorkTimeModel::class)->create([
        'name' => 'Standard 40h',
        'weekly_hours' => 40,
        'work_days_per_week' => 5,
        'annual_vacation_days' => 30,
        'overtime_compensation' => OvertimeCompensationEnum::TimeOff,
        'is_active' => true,
    ]);

    $department = app(EmployeeDepartment::class)->create([
        'name' => 'Development',
        'is_active' => true,
    ]);

    $this->createEmployee = function (
        string $lastname,
        ?int $departmentId,
        array $attributes = []
    ) use ($workTimeModel): Employee {
        $employee = app(Employee::class)->create(array_merge([
            'tenant_id' => $this->dbTenant->getKey(),
            'firstname' => 'Test',
            'lastname' => $lastname,
            'employee_department_id' => $departmentId,
            'is_active' => true,
            'employment_date' => now()->subYear(),
            'salary_type' => SalaryTypeEnum::Monthly,
            'base_salary' => 1000,
            'employer_contribution_rate' => 20,
        ], $attributes));

        app(EmployeeWorkTimeModel::class)->create([
            'employee_id' => $employee->getKey(),
            'work_time_model_id' => $workTimeModel->getKey(),
            'valid_from' => now()->subYear(),
        ]);

        return $employee;
    };

    ($this->createEmployee)('Developer', $department->getKey(), ['base_salary' => 3000]);
    ($this->createEmployee)('Assistant', null);
    ($this->createEmployee)('Former', $department->getKey(), ['termination_date' => now()->subMonth()]);
});

test('box sums the costs of employed employees', function (): void {
    Livewire::test(PersonnelCostsBox::class)
        ->assertOk()
        ->assertSet('sum', Number::currency(4800));
});

test('chart groups the costs by department', function (): void {
    Livewire::test(PersonnelCostsByDepartmentChart::class)
        ->assertOk()
        ->assertSet('xaxis.categories', ['Development', __('No Department')])
        ->assertSet('series.0.data', [3600, 1200]);
});

test('chart keeps departments with the same name apart', function (): void {
    $department = app(EmployeeDepartment::class)->create([
        'name' => 'Development',
        'is_active' => true,
    ]);

    ($this->createEmployee)('Namesake', $department->getKey(), ['base_salary' => 2000]);

    Livewire::test(PersonnelCostsByDepartmentChart::class)
        ->assertOk()
        ->assertSet('xaxis.categories', ['Development', 'Development', __('No Department')])
        ->assertSet('series.0.data', [3600, 2400, 1200]);
});

test('chart formats the cost axis as money and keeps the department names', function (): void {
    $js = Livewire::test(PersonnelCostsByDepartmentChart::class)->effects['js'];

    expect($js['xAxisFormatter'])->toContain('format.money(val)')
        ->and($js['yAxisFormatter'])->not->toContain('format.money');
});

test('list shows the costs per employee', function (): void {
    Livewire::test(PersonnelCostsPerEmployeeWidget::class)
        ->assertOk()
        ->assertCount('employees', 2)
        ->assertSet('employees.0.name', 'Test Developer')
        ->assertSet('employees.0.total', Number::currency(3600));
});

test('widgets require their widget permission', function (string $widget, string $name): void {
    Permission::findOrCreate('widget.' . $name, 'web');

    Livewire::test($widget)->assertForbidden();
})
    ->with([
        [PersonnelCostsBox::class, 'widgets.human-resources.personnel-costs-box'],
        [
            PersonnelCostsByDepartmentChart::class,
            'widgets.human-resources.personnel-costs-by-department-chart',
        ],
        [
            PersonnelCostsPerEmployeeWidget::class,
            'widgets.human-resources.personnel-costs-per-employee-widget',
        ],
    ]);
