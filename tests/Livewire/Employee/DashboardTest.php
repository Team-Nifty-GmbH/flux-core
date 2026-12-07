<?php

use FluxErp\Livewire\Employee\Dashboard;
use FluxErp\Models\Permission;
use FluxErp\Models\Role;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(Dashboard::class)
        ->assertOk();
});

test('does not accept another employee from the client', function (): void {
    Livewire::test(Dashboard::class, ['employeeId' => 1])
        ->set('employeeId', 2);
})->throws(CannotUpdateLockedPropertyException::class);

test('cannot be saved as role default even with the permission to manage roles', function (): void {
    $role = Role::findOrCreate('Sales', 'web');
    Permission::findOrCreate(route_to_permission('settings.permissions', false), 'web');
    $this->user->givePermissionTo(route_to_permission('settings.permissions', false));

    Livewire::test(Dashboard::class)
        ->assertDontSee('Save as role default')
        ->call('saveAsRoleDashboard', $role->getKey())
        ->assertForbidden();

    $this->assertDatabaseMissing('widgets', [
        'widgetable_type' => morph_alias(Role::class),
    ]);
});
