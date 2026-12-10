<?php

use FluxErp\Actions\WageType\DeleteWageType;
use FluxErp\Enums\PaymentIntervalEnum;
use FluxErp\Models\Employee;
use FluxErp\Models\SalaryComponent;
use FluxErp\Models\WageType;
use Illuminate\Validation\ValidationException;

test('a wage type used by a salary component can not be deleted', function (): void {
    $wageType = app(WageType::class)->create(['name' => 'Bonus', 'code' => '1200']);
    app(SalaryComponent::class)->create([
        'employee_id' => app(Employee::class)->create([
            'tenant_id' => $this->dbTenant->getKey(),
            'firstname' => 'Test',
            'lastname' => 'Employee',
            'is_active' => true,
        ])->getKey(),
        'wage_type_id' => $wageType->getKey(),
        'name' => 'Bonus',
        'amount' => 100,
        'payment_interval' => PaymentIntervalEnum::Monthly,
    ]);

    expect(fn () => DeleteWageType::make(['id' => $wageType->getKey()])->validate()->execute())
        ->toThrow(ValidationException::class);

    $this->assertNotSoftDeleted('wage_types', ['id' => $wageType->getKey()]);
});

test('an unused wage type can be deleted', function (): void {
    $wageType = app(WageType::class)->create(['name' => 'Bonus', 'code' => '1200']);

    DeleteWageType::make(['id' => $wageType->getKey()])->validate()->execute();

    $this->assertSoftDeleted('wage_types', ['id' => $wageType->getKey()]);
});
