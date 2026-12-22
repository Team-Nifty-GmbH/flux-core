<?php

use FluxErp\Actions\Role\CreateRoleFromTemplate;
use FluxErp\Facades\RoleTemplate;
use FluxErp\Models\Language;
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

test('a pattern ending in a star matches every permission below it', function (): void {
    Permission::findOrCreate('action.transaction.create', 'web');
    Permission::findOrCreate('action.transaction.update', 'web');
    Permission::findOrCreate('action.transactions_export.create', 'web');
    Permission::findOrCreate('action.purchase_invoice.create', 'web');
    Permission::findOrCreate('action.purchaseXinvoice.create', 'web');
    RoleTemplate::register(
        key: 'bookkeeping',
        name: 'Bookkeeping',
        permissions: ['action.transaction.*', 'action.purchase_invoice.*'],
    );

    $role = CreateRoleFromTemplate::make(['template' => 'bookkeeping'])->validate()->execute();

    expect($role->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['action.purchase_invoice.create', 'action.transaction.create', 'action.transaction.update']);

    RoleTemplate::unregister('bookkeeping');
});

test('a pattern with a leading exclamation mark excludes permissions', function (): void {
    Permission::findOrCreate('action.agent.create', 'web');
    Permission::findOrCreate('action.agent_rule.create', 'web');
    Permission::findOrCreate('action.order.create', 'web');
    RoleTemplate::register(key: 'owner', name: 'Owner', permissions: ['action.*', '!action.agent.*']);

    $role = CreateRoleFromTemplate::make(['template' => 'owner'])->validate()->execute();

    expect($role->permissions->pluck('name')->all())
        ->toContain('action.order.create', 'action.agent_rule.create')
        ->not->toContain('action.agent.create');

    RoleTemplate::unregister('owner');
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

test('the role takes the template name in the default language, whatever the locale of the user', function (): void {
    Language::factory()->create(['language_code' => 'de', 'is_default' => true]);
    app('translator')->addLines(['*.Front Desk' => 'Empfang'], 'de');
    app()->setLocale('en');

    expect(CreateRoleFromTemplate::make(['template' => 'front-desk'])->validate()->execute()->name)
        ->toBe('Empfang');
});

test('the permission name of the action uses underscores like every derived action name', function (): void {
    expect(CreateRoleFromTemplate::name())->toBe('role.create_from_template');
});
