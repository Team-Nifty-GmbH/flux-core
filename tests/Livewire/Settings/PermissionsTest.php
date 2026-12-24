<?php

use FluxErp\Facades\RoleTemplate;
use FluxErp\Livewire\Settings\Permissions;
use FluxErp\Models\Permission;
use FluxErp\Models\Role;
use Livewire\Livewire;
use function Livewire\invade;

test('renders successfully', function (): void {
    Livewire::test(Permissions::class)
        ->assertOk();
});

test('edit with null resets form and opens modal', function (): void {
    Livewire::test(Permissions::class)
        ->call('edit', null)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('roleForm.id', null)
        ->assertSet('roleForm.name', null)
        ->assertSet('roleForm.guard_name', null)
        ->assertOpensModal('edit-role-permissions-modal');
});

test('a role mirrored to sanctum offers and saves the permissions that exist under sanctum only', function (): void {
    Permission::findOrCreate('orders.get', 'web');
    Permission::findOrCreate('orders.get', 'sanctum');
    Permission::findOrCreate('api.reports', 'sanctum');

    $component = Livewire::test(Permissions::class)
        ->call('edit', null)
        ->set('roleForm.name', 'Front Desk')
        ->set('roleForm.guard_name', 'web');

    expect(array_column($component->instance()->getPermissionTree(), 'id'))->not->toContain('api');

    $component->set('roleForm.has_sanctum_mirror', true);

    expect(array_column($component->instance()->getPermissionTree(), 'id'))->toContain('api');

    $component->set('roleForm.permissions', ['orders.get', 'api.reports'])
        ->call('save')
        ->assertReturned(true);

    $role = Role::query()->where('name', 'Front Desk')->where('guard_name', 'web')->first();

    expect($role->permissions->pluck('name')->all())->toBe(['orders.get'])
        ->and($role->sanctumMirror()->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['api.reports', 'orders.get']);

    Livewire::test(Permissions::class)
        ->call('edit', $role->getKey())
        ->assertSet('roleForm.has_sanctum_mirror', true)
        ->assertSet('roleForm.permissions', ['orders.get', 'api.reports']);
});

test('creates a role from a registered template', function (): void {
    Permission::findOrCreate('orders.get', 'web');
    RoleTemplate::register(key: 'front-desk', name: 'Front Desk', permissions: ['orders.get']);

    Livewire::test(Permissions::class)
        ->set('roleTemplate', 'front-desk')
        ->call('createFromTemplate')
        ->assertReturned(true)
        ->assertSet('roleTemplate', null);

    expect(Role::query()->where('name', 'Front Desk')->where('guard_name', 'web')->first()?->has_sanctum_mirror)
        ->toBeTrue();

    RoleTemplate::unregister('front-desk');
});

test('creates a role from a template under the name given in the modal', function (): void {
    Permission::findOrCreate('orders.get', 'web');
    RoleTemplate::register(key: 'front-desk', name: 'Front Desk', permissions: ['orders.get']);

    Livewire::test(Permissions::class)
        ->set('roleTemplate', 'front-desk')
        ->assertSet('roleTemplateName', 'Front Desk')
        ->set('roleTemplateName', 'Reception')
        ->call('createFromTemplate')
        ->assertReturned(true)
        ->assertSet('roleTemplateName', null);

    expect(Role::query()->where('name', 'Reception')->where('guard_name', 'web')->exists())->toBeTrue()
        ->and(Role::query()->where('name', 'Front Desk')->exists())->toBeFalse();

    RoleTemplate::unregister('front-desk');
});

test('row actions pass x-cloak as a named attribute', function (): void {
    $actions = invade(Livewire::test(Permissions::class)->instance())->getRowActions();

    foreach ($actions as $action) {
        expect($action->attributes)->not->toContain('x-cloak');
    }

    expect(collect($actions)->filter(fn ($action) => data_get($action->attributes, 'x-cloak') === true))
        ->toHaveCount(2);
});
