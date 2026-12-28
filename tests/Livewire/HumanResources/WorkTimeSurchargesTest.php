<?php

use FluxErp\Livewire\HumanResources\WorkTimeSurcharges;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(WorkTimeSurcharges::class)
        ->assertOk();
});
