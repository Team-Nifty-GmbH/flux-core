<?php

use FluxErp\Actions\Role\CreateRoleFromTemplate;
use FluxErp\Facades\RoleTemplate;
use FluxErp\Models\Permission;
use FluxErp\Models\Role;

/**
 * Packages register role templates; a template creates a role once, after that the
 * role belongs to the customer and a changed template leaves it alone.
 */
beforeEach(function (): void {
    Permission::findOrCreate('orders.get', 'web');
    Permission::findOrCreate('orders.get', 'sanctum');
    Permission::findOrCreate('api.reports', 'sanctum');

    RoleTemplate::register(
        key: 'front-desk',
        name: 'Front Desk',
        permissions: ['orders.get', 'api.reports', 'unknown.permission'],
    );
});

afterEach(function (): void {
    RoleTemplate::unregister('front-desk');
});

test('a registered template is listed', function (): void {
    expect(RoleTemplate::all())->toHaveKey('front-desk')
        ->and(RoleTemplate::all()['front-desk']['name'])->toBe('Front Desk');
});

test('a template creates a mirrored role with the permissions that exist', function (): void {
    $role = CreateRoleFromTemplate::make(['template' => 'front-desk'])->validate()->execute();

    expect($role->name)->toBe('Front Desk')
        ->and($role->guard_name)->toBe('web')
        ->and($role->has_sanctum_mirror)->toBeTrue()
        ->and($role->permissions->pluck('name')->all())->toBe(['orders.get'])
        ->and($role->sanctumMirror()->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['api.reports', 'orders.get']);
});

test('a template takes a different name for the role', function (): void {
    $role = CreateRoleFromTemplate::make(['template' => 'front-desk', 'name' => 'Reception'])
        ->validate()
        ->execute();

    expect($role->name)->toBe('Reception');
});

test('an unknown template is refused', function (): void {
    CreateRoleFromTemplate::assertValidationErrors(['template' => 'nope'], 'template');

    expect(Role::query()->where('name', 'Front Desk')->exists())->toBeFalse();
});

test('a template does not create the same role twice', function (): void {
    CreateRoleFromTemplate::make(['template' => 'front-desk'])->validate()->execute();

    CreateRoleFromTemplate::assertValidationErrors(['template' => 'front-desk'], 'name');

    expect(Role::query()->where('name', 'Front Desk')->where('guard_name', 'web')->count())->toBe(1);
});
