<?php

use FluxErp\Actions\Role\CreateRole;
use FluxErp\Actions\Role\DeleteRole;
use FluxErp\Actions\Role\UpdateRole;
use FluxErp\Actions\Role\UpdateRolePermissions;
use FluxErp\Actions\Role\UpdateRoleUsers;
use FluxErp\Actions\Role\UpdateUserRoles;
use FluxErp\Models\Permission;
use FluxErp\Models\Role;
use FluxErp\Models\User;

/**
 * A role with has_sanctum_mirror keeps a role of the same name under the sanctum guard
 * in step, so API and AI clients get the same permissions and users as the interface.
 */
function sanctumMirrorOf(string $name): ?Role
{
    return Role::query()
        ->where('name', $name)
        ->where('guard_name', 'sanctum')
        ->first();
}

beforeEach(function (): void {
    $this->webOrders = Permission::findOrCreate('orders.get', 'web');
    $this->sanctumOrders = Permission::findOrCreate('orders.get', 'sanctum');
    $this->webProducts = Permission::findOrCreate('products.get', 'web');
    $this->sanctumProducts = Permission::findOrCreate('products.get', 'sanctum');
    // Exists under sanctum only, like the permissions guarding API servers.
    $this->sanctumOnly = Permission::findOrCreate('api.reports', 'sanctum');
    $this->otherUser = User::factory()->create(['is_active' => true]);
});

test('creating a mirrored role creates the sanctum role with the same permissions and users', function (): void {
    CreateRole::make([
        'name' => 'Front Desk',
        'guard_name' => 'web',
        'has_sanctum_mirror' => true,
        'permissions' => [$this->webOrders->getKey()],
        'users' => [$this->otherUser->getKey()],
    ])->validate()->execute();

    $mirror = sanctumMirrorOf('Front Desk');

    expect($mirror)->not->toBeNull()
        ->and($mirror->permissions->pluck('id')->all())->toBe([$this->sanctumOrders->getKey()])
        ->and($mirror->users->pluck('id')->all())->toBe([$this->otherUser->getKey()]);
});

test('a role without the switch gets no sanctum role', function (): void {
    CreateRole::make([
        'name' => 'Front Desk',
        'guard_name' => 'web',
        'permissions' => [$this->webOrders->getKey()],
    ])->validate()->execute();

    expect(sanctumMirrorOf('Front Desk'))->toBeNull();
});

test('a sanctum only permission sent with a mirrored role lands on the sanctum role', function (): void {
    $role = CreateRole::make([
        'name' => 'Front Desk',
        'guard_name' => 'web',
        'has_sanctum_mirror' => true,
        'permissions' => [$this->webOrders->getKey(), $this->sanctumOnly->getKey()],
    ])->validate()->execute();

    expect($role->permissions->pluck('name')->all())->toBe(['orders.get'])
        ->and(sanctumMirrorOf('Front Desk')->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['api.reports', 'orders.get']);
});

test('updating permissions of a mirrored role mirrors them and keeps sanctum only permissions', function (): void {
    $role = CreateRole::make([
        'name' => 'Front Desk',
        'guard_name' => 'web',
        'has_sanctum_mirror' => true,
        'permissions' => [$this->webOrders->getKey(), $this->sanctumOnly->getKey()],
    ])->validate()->execute();

    UpdateRolePermissions::make([
        'id' => $role->getKey(),
        'permissions' => [$this->webProducts->getKey()],
    ])->validate()->execute();

    UpdateRolePermissions::make([
        'id' => $role->getKey(),
        'give' => false,
        'permissions' => [$this->webOrders->getKey()],
    ])->validate()->execute();

    expect(sanctumMirrorOf('Front Desk')->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['api.reports', 'products.get']);
});

test('update role syncs permissions, users and the name of the sanctum role', function (): void {
    $role = CreateRole::make([
        'name' => 'Front Desk',
        'guard_name' => 'web',
        'has_sanctum_mirror' => true,
        'permissions' => [$this->webOrders->getKey()],
        'users' => [$this->otherUser->getKey()],
    ])->validate()->execute();

    UpdateRole::make([
        'id' => $role->getKey(),
        'name' => 'Reception',
        'permissions' => [$this->webProducts->getKey(), $this->sanctumOnly->getKey()],
        'users' => [$this->user->getKey()],
    ])->validate()->execute();

    $mirror = sanctumMirrorOf('Reception');

    expect(sanctumMirrorOf('Front Desk'))->toBeNull()
        ->and($mirror->permissions->pluck('name')->sort()->values()->all())->toBe(['api.reports', 'products.get'])
        ->and($mirror->users->pluck('id')->all())->toBe([$this->user->getKey()])
        ->and($role->fresh()->permissions->pluck('name')->all())->toBe(['products.get']);
});

test('switching the mirror on later creates the sanctum role, switching it off removes it', function (): void {
    $role = CreateRole::make([
        'name' => 'Front Desk',
        'guard_name' => 'web',
        'permissions' => [$this->webOrders->getKey()],
    ])->validate()->execute();

    UpdateRole::make(['id' => $role->getKey(), 'has_sanctum_mirror' => true])->validate()->execute();

    expect(sanctumMirrorOf('Front Desk')->permissions->pluck('name')->all())->toBe(['orders.get']);

    UpdateRole::make(['id' => $role->getKey(), 'has_sanctum_mirror' => false])->validate()->execute();

    expect(sanctumMirrorOf('Front Desk'))->toBeNull()
        ->and(Role::query()->whereKey($role->getKey())->exists())->toBeTrue();
});

test('users follow the mirrored role from both sides', function (): void {
    $role = CreateRole::make([
        'name' => 'Front Desk',
        'guard_name' => 'web',
        'has_sanctum_mirror' => true,
    ])->validate()->execute();

    UpdateRoleUsers::make(['id' => $role->getKey(), 'users' => [$this->otherUser->getKey()]])
        ->validate()->execute();

    expect(sanctumMirrorOf('Front Desk')->users->pluck('id')->all())->toBe([$this->otherUser->getKey()]);

    UpdateUserRoles::make(['user_id' => $this->user->getKey(), 'roles' => [$role->getKey()]])
        ->validate()->execute();

    expect(sanctumMirrorOf('Front Desk')->users->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->user->getKey(), $this->otherUser->getKey()])->sort()->values()->all());

    UpdateUserRoles::make(['user_id' => $this->otherUser->getKey(), 'roles' => [], 'sync' => true])
        ->validate()->execute();

    expect(sanctumMirrorOf('Front Desk')->users->pluck('id')->all())->toBe([$this->user->getKey()]);
});

test('deleting a mirrored role deletes the sanctum role', function (): void {
    $role = CreateRole::make([
        'name' => 'Front Desk',
        'guard_name' => 'web',
        'has_sanctum_mirror' => true,
    ])->validate()->execute();

    DeleteRole::make(['id' => $role->getKey()])->validate()->execute();

    expect(sanctumMirrorOf('Front Desk'))->toBeNull();
});

test('a sanctum role cannot mirror itself', function (): void {
    CreateRole::assertValidationErrors([
        'name' => 'Api Client',
        'guard_name' => 'sanctum',
        'has_sanctum_mirror' => true,
    ], 'has_sanctum_mirror');

    expect(Role::query()->where('name', 'Api Client')->exists())->toBeFalse();
});

test('a sanctum role can be created without naming the mirror switch', function (): void {
    $role = CreateRole::make([
        'name' => 'Api Client',
        'guard_name' => 'sanctum',
    ])->validate()->execute();

    expect($role->guard_name)->toBe('sanctum')
        ->and($role->has_sanctum_mirror)->toBeFalse();
});

test('the sanctum role is linked to the role it mirrors', function (): void {
    $role = CreateRole::make([
        'name' => 'Front Desk',
        'guard_name' => 'web',
        'has_sanctum_mirror' => true,
    ])->validate()->execute();

    expect(sanctumMirrorOf('Front Desk')->parent_id)->toBe($role->getKey());
});

test('a sanctum role of the same name that is not the mirror blocks switching the mirror on', function (): void {
    $role = CreateRole::make([
        'name' => 'Front Desk',
        'guard_name' => 'web',
        'permissions' => [$this->webOrders->getKey()],
    ])->validate()->execute();
    $foreign = Role::create(['name' => 'Front Desk', 'guard_name' => 'sanctum']);
    $foreign->givePermissionTo($this->sanctumOnly);

    UpdateRole::assertValidationErrors(
        ['id' => $role->getKey(), 'has_sanctum_mirror' => true],
        'has_sanctum_mirror'
    );

    expect($foreign->fresh()->parent_id)->toBeNull()
        ->and($foreign->fresh()->permissions->pluck('name')->all())->toBe(['api.reports']);
});

test('a mirrored role cannot be renamed to the name of a foreign sanctum role', function (): void {
    $role = CreateRole::make([
        'name' => 'Front Desk',
        'guard_name' => 'web',
        'has_sanctum_mirror' => true,
    ])->validate()->execute();
    Role::create(['name' => 'Reception', 'guard_name' => 'sanctum']);

    UpdateRole::assertValidationErrors(['id' => $role->getKey(), 'name' => 'Reception'], 'name');

    expect(sanctumMirrorOf('Front Desk')->parent_id)->toBe($role->getKey());
});

test('updating the roles of a user leaves mirrors of other roles alone', function (): void {
    $frontDesk = CreateRole::make([
        'name' => 'Front Desk',
        'guard_name' => 'web',
        'has_sanctum_mirror' => true,
    ])->validate()->execute();
    CreateRole::make([
        'name' => 'Warehouse',
        'guard_name' => 'web',
        'has_sanctum_mirror' => true,
        'permissions' => [$this->webOrders->getKey()],
    ])->validate()->execute();
    sanctumMirrorOf('Warehouse')->givePermissionTo($this->sanctumProducts);

    UpdateUserRoles::make(['user_id' => $this->otherUser->getKey(), 'roles' => [$frontDesk->getKey()]])
        ->validate()->execute();

    expect(sanctumMirrorOf('Front Desk')->users->pluck('id')->all())->toBe([$this->otherUser->getKey()])
        ->and(sanctumMirrorOf('Warehouse')->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['orders.get', 'products.get']);
});
