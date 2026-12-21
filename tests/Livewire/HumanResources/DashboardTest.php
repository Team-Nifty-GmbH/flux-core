<?php

use FluxErp\Livewire\HumanResources\Dashboard;
use FluxErp\Models\Permission;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(Dashboard::class)
        ->assertOk();
});

test('offers saving as role default with the permission to manage roles', function (): void {
    Permission::findOrCreate(route_to_permission('settings.permissions', false), 'web');
    $this->user->givePermissionTo(route_to_permission('settings.permissions', false));

    Livewire::withoutLazyLoading()
        ->test(Dashboard::class)
        ->assertSee('Save as role default');
});
