<?php

use FluxErp\Enums\SurchargeTypeEnum;
use FluxErp\Livewire\Settings\WorkTimeSurchargeTypes;
use FluxErp\Models\WorkTimeSurchargeType;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(WorkTimeSurchargeTypes::class)
        ->assertOk();
});

test('can create a night surcharge type', function (): void {
    Livewire::test(WorkTimeSurchargeTypes::class)
        ->set('workTimeSurchargeTypeForm.name', 'Night shift')
        ->set('workTimeSurchargeTypeForm.surcharge_type_enum', SurchargeTypeEnum::Night)
        ->set('workTimeSurchargeTypeForm.percentage', 25)
        ->set('workTimeSurchargeTypeForm.time_from', '20:00')
        ->set('workTimeSurchargeTypeForm.time_to', '06:00')
        ->set('workTimeSurchargeTypeForm.is_tax_free', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    $type = WorkTimeSurchargeType::query()->where('name', 'Night shift')->sole();

    expect($type->surcharge_type_enum->value)->toBe(SurchargeTypeEnum::Night)
        ->and($type->time_from)->toStartWith('20:00')
        ->and($type->is_tax_free)->toBeTrue();
});

test('a night surcharge type needs a time window', function (): void {
    Livewire::test(WorkTimeSurchargeTypes::class)
        ->set('workTimeSurchargeTypeForm.name', 'Night shift')
        ->set('workTimeSurchargeTypeForm.surcharge_type_enum', SurchargeTypeEnum::Night)
        ->set('workTimeSurchargeTypeForm.percentage', 25)
        ->call('save')
        ->assertHasErrors(['workTimeSurchargeTypeForm.time_from', 'workTimeSurchargeTypeForm.time_to']);

    expect(WorkTimeSurchargeType::query()->exists())->toBeFalse();
});

test('editing a type fills the form with hours and minutes', function (): void {
    $type = app(WorkTimeSurchargeType::class)->create([
        'name' => 'Night shift',
        'surcharge_type_enum' => SurchargeTypeEnum::Night,
        'percentage' => 25,
        'time_from' => '20:00',
        'time_to' => '06:00',
    ]);

    Livewire::test(WorkTimeSurchargeTypes::class)
        ->call('edit', $type->getKey())
        ->assertSet('workTimeSurchargeTypeForm.time_from', '20:00')
        ->assertSet('workTimeSurchargeTypeForm.time_to', '06:00')
        ->set('workTimeSurchargeTypeForm.percentage', 30)
        ->call('save')
        ->assertHasNoErrors();

    expect(bccomp($type->refresh()->percentage, 30))->toBe(0);
});

test('a time window needs both a start and an end', function (string $filled, string $missing): void {
    Livewire::test(WorkTimeSurchargeTypes::class)
        ->set('workTimeSurchargeTypeForm.name', 'Sunday')
        ->set('workTimeSurchargeTypeForm.surcharge_type_enum', SurchargeTypeEnum::Sunday)
        ->set('workTimeSurchargeTypeForm.percentage', 50)
        ->set('workTimeSurchargeTypeForm.' . $filled, '14:00')
        ->call('save')
        ->assertHasErrors(['workTimeSurchargeTypeForm.' . $missing]);

    expect(WorkTimeSurchargeType::query()->exists())->toBeFalse();
})->with([
    'start only' => ['time_from', 'time_to'],
    'end only' => ['time_to', 'time_from'],
]);

test('an existing type cannot be left with half a time window', function (): void {
    $type = app(WorkTimeSurchargeType::class)->create([
        'name' => 'Sunday',
        'surcharge_type_enum' => SurchargeTypeEnum::Sunday,
        'percentage' => 50,
    ]);

    Livewire::test(WorkTimeSurchargeTypes::class)
        ->call('edit', $type->getKey())
        ->set('workTimeSurchargeTypeForm.time_from', '14:00')
        ->call('save')
        ->assertHasErrors(['workTimeSurchargeTypeForm.time_to']);

    expect($type->refresh()->time_from)->toBeNull();
});
