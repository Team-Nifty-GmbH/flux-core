<?php

use FluxErp\Actions\SalaryComponent\CreateSalaryComponent;
use FluxErp\Actions\SalaryComponent\DeleteSalaryComponent;
use FluxErp\Actions\SalaryComponent\UpdateSalaryComponent;
use FluxErp\Enums\PaymentIntervalEnum;
use FluxErp\Models\Employee;
use FluxErp\Models\WageType;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->employee = app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);
});

test('create, update and delete salary component', function (): void {
    $salaryComponent = CreateSalaryComponent::make([
        'employee_id' => $this->employee->getKey(),
        'name' => 'Allowance',
        'amount' => 50,
        'payment_interval' => PaymentIntervalEnum::Monthly->value,
    ])
        ->validate()
        ->execute();

    expect($salaryComponent->payment_interval)->toBe(PaymentIntervalEnum::Monthly);

    $salaryComponent = UpdateSalaryComponent::make([
        'id' => $salaryComponent->getKey(),
        'amount' => 75,
    ])
        ->validate()
        ->execute();

    expect(bccomp($salaryComponent->amount, '75', 2))->toBe(0);

    DeleteSalaryComponent::make(['id' => $salaryComponent->getKey()])
        ->validate()
        ->execute();

    $this->assertSoftDeleted('salary_components', ['id' => $salaryComponent->getKey()]);
});

test('create rejects unknown interval and inverted validity', function (array $data): void {
    CreateSalaryComponent::make(array_merge([
        'employee_id' => $this->employee->getKey(),
        'name' => 'Allowance',
        'amount' => 50,
        'payment_interval' => PaymentIntervalEnum::Monthly->value,
    ], $data))
        ->validate();
})
    ->with([
        'interval' => [['payment_interval' => 'daily']],
        'validity' => [['valid_from' => '2026-02-01', 'valid_until' => '2026-01-01']],
    ])
    ->throws(ValidationException::class);

test('update rejects a validity that ends before the stored start', function (): void {
    $salaryComponent = CreateSalaryComponent::make([
        'employee_id' => $this->employee->getKey(),
        'name' => 'Allowance',
        'amount' => 50,
        'payment_interval' => PaymentIntervalEnum::Monthly->value,
        'valid_from' => '2026-02-01',
    ])
        ->validate()
        ->execute();

    UpdateSalaryComponent::make([
        'id' => $salaryComponent->getKey(),
        'valid_until' => '2026-01-01',
    ])
        ->validate();
})
    ->throws(ValidationException::class);

test('create requires a start for intervals that are anchored on it', function (PaymentIntervalEnum $paymentInterval): void {
    CreateSalaryComponent::make([
        'employee_id' => $this->employee->getKey(),
        'name' => 'Bonus',
        'amount' => 50,
        'payment_interval' => $paymentInterval->value,
    ])
        ->validate();
})
    ->with([PaymentIntervalEnum::Once, PaymentIntervalEnum::Quarterly, PaymentIntervalEnum::Annual])
    ->throws(ValidationException::class);

test('update can not drop the start of an anchored component', function (PaymentIntervalEnum $paymentInterval): void {
    $salaryComponent = CreateSalaryComponent::make([
        'employee_id' => $this->employee->getKey(),
        'name' => 'Bonus',
        'amount' => 50,
        'payment_interval' => $paymentInterval->value,
        'valid_from' => '2026-03-01',
    ])
        ->validate()
        ->execute();

    expect(fn () => UpdateSalaryComponent::make([
        'id' => $salaryComponent->getKey(),
        'valid_from' => null,
    ])->validate()->execute())
        ->toThrow(ValidationException::class);

    expect($salaryComponent->refresh()->valid_from->toDateString())->toBe('2026-03-01');
})
    ->with([
        PaymentIntervalEnum::Once,
        PaymentIntervalEnum::Quarterly,
        PaymentIntervalEnum::Annual,
    ]);

test('update keeps an assigned wage type that was deactivated since', function (): void {
    $wageType = app(WageType::class)->create(['name' => 'Bonus', 'code' => '1200']);
    $salaryComponent = CreateSalaryComponent::make([
        'employee_id' => $this->employee->getKey(),
        'wage_type_id' => $wageType->getKey(),
        'name' => 'Bonus',
        'amount' => 50,
        'payment_interval' => PaymentIntervalEnum::Monthly->value,
    ])
        ->validate()
        ->execute();

    $wageType->update(['is_active' => false]);

    $salaryComponent = UpdateSalaryComponent::make([
        'id' => $salaryComponent->getKey(),
        'wage_type_id' => $wageType->getKey(),
        'amount' => 60,
    ])
        ->validate()
        ->execute();

    expect($salaryComponent->wage_type_id)->toBe($wageType->getKey());

    $otherInactive = app(WageType::class)->create([
        'name' => 'Old',
        'code' => '1300',
        'is_active' => false,
    ]);

    expect(fn () => UpdateSalaryComponent::make([
        'id' => $salaryComponent->getKey(),
        'wage_type_id' => $otherInactive->getKey(),
    ])->validate())
        ->toThrow(ValidationException::class);
});
