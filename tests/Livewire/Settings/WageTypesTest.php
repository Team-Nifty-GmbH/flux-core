<?php

use FluxErp\Livewire\Settings\WageTypes;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(WageTypes::class)
        ->assertOk();
});

test('creates a wage type through the form', function (): void {
    Livewire::test(WageTypes::class)
        ->call('edit')
        ->set('wageTypeForm.name', 'Bonus')
        ->set('wageTypeForm.code', '1200')
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true);

    $this->assertDatabaseHas('wage_types', [
        'name' => 'Bonus',
        'code' => '1200',
        'is_active' => true,
    ]);
});
