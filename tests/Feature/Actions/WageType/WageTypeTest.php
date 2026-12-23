<?php

use FluxErp\Actions\WageType\CreateWageType;
use FluxErp\Actions\WageType\UpdateWageType;
use FluxErp\Models\WageType;

test('only one wage type is used for the base salary and one for the hourly wage', function (): void {
    $first = CreateWageType::make([
        'name' => 'Salary',
        'is_base_salary' => true,
        'is_hourly_wage' => true,
    ])
        ->validate()
        ->execute();
    $second = CreateWageType::make(['name' => 'New salary', 'is_base_salary' => true])
        ->validate()
        ->execute();

    expect($first->refresh()->is_base_salary)->toBeFalse()
        ->and($first->is_hourly_wage)->toBeTrue()
        ->and($second->is_base_salary)->toBeTrue();

    $third = app(WageType::class)->create(['name' => 'New hourly wage']);
    UpdateWageType::make(['id' => $third->getKey(), 'is_hourly_wage' => true])
        ->validate()
        ->execute();

    expect($first->refresh()->is_hourly_wage)->toBeFalse()
        ->and($third->refresh()->is_hourly_wage)->toBeTrue()
        ->and($second->refresh()->is_base_salary)->toBeTrue();
});
