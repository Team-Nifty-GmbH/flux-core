<?php

use FluxErp\Actions\Permission\UpdateUserPermissions;
use FluxErp\Models\Permission;

beforeEach(function (): void {
    $this->web = Permission::findOrCreate('test.orders', 'web');
    $this->sanctum = Permission::findOrCreate('test.orders', 'sanctum');
    $this->otherWeb = Permission::findOrCreate('test.products', 'web');
    $this->otherSanctum = Permission::findOrCreate('test.products', 'sanctum');
    $this->token = Permission::findOrCreate('test.orders', 'token');
});

function directPermissionIds(): array
{
    return test()->user
        ->permissions()
        ->pluck('permissions.id')
        ->sort()
        ->values()
        ->all();
}

test('sync keeps, adds and removes permissions of both guards', function (): void {
    $this->user->givePermissionTo(collect([$this->web, $this->sanctum]));

    UpdateUserPermissions::make([
        'user_id' => $this->user->getKey(),
        'permissions' => [$this->web->getKey(), $this->sanctum->getKey()],
        'sync' => true,
    ])->validate()->execute();

    expect(directPermissionIds())->toBe([$this->web->getKey(), $this->sanctum->getKey()]);

    UpdateUserPermissions::make([
        'user_id' => $this->user->getKey(),
        'permissions' => [$this->otherWeb->getKey(), $this->otherSanctum->getKey()],
        'sync' => true,
    ])->validate()->execute();

    expect(directPermissionIds())->toBe([$this->otherWeb->getKey(), $this->otherSanctum->getKey()]);
});

test('sync with an empty list removes the permissions of both guards', function (): void {
    $this->user->givePermissionTo(collect([$this->web, $this->sanctum]));

    UpdateUserPermissions::make([
        'user_id' => $this->user->getKey(),
        'permissions' => [],
        'sync' => true,
    ])->validate()->execute();

    expect(directPermissionIds())->toBe([]);
});

test('give adds exactly the given permission', function (string $given): void {
    $this->user->givePermissionTo($this->otherWeb);

    UpdateUserPermissions::make([
        'user_id' => $this->user->getKey(),
        'permissions' => [$this->{$given}->getKey()],
    ])->validate()->execute();

    expect(directPermissionIds())->toEqualCanonicalizing([$this->otherWeb->getKey(), $this->{$given}->getKey()]);
})->with(['web', 'sanctum']);

test('revoke removes only the given permission, not its namesake in the other guard', function (string $revoked, string $kept): void {
    $this->user->givePermissionTo(collect([$this->web, $this->sanctum]));

    UpdateUserPermissions::make([
        'user_id' => $this->user->getKey(),
        'permissions' => [$this->{$revoked}->getKey()],
        'give' => false,
    ])->validate()->execute();

    expect(directPermissionIds())->toBe([$this->{$kept}->getKey()]);
})->with([
    ['web', 'sanctum'],
    ['sanctum', 'web'],
]);

test('rejects a new permission of a guard the user does not have', function (array $mode): void {
    $this->user->givePermissionTo(collect([$this->web, $this->sanctum]));

    UpdateUserPermissions::assertValidationErrors(array_merge([
        'user_id' => $this->user->getKey(),
        'permissions' => [$this->web->getKey(), $this->token->getKey()],
    ], $mode), 'permissions');

    expect(directPermissionIds())->toBe([$this->web->getKey(), $this->sanctum->getKey()]);
})->with([
    'sync' => [['sync' => true]],
    'give' => [['give' => true]],
]);

test('sync keeps a held permission of a foreign guard while others change', function (): void {
    $this->user->permissions()->attach($this->token);

    UpdateUserPermissions::make([
        'user_id' => $this->user->getKey(),
        'permissions' => [$this->token->getKey(), $this->web->getKey()],
        'sync' => true,
    ])->validate()->execute();

    expect(directPermissionIds())->toEqualCanonicalizing([$this->token->getKey(), $this->web->getKey()]);

    UpdateUserPermissions::make([
        'user_id' => $this->user->getKey(),
        'permissions' => [$this->token->getKey()],
        'sync' => true,
    ])->validate()->execute();

    expect(directPermissionIds())->toBe([$this->token->getKey()]);
});

test('a held permission of a foreign guard can be removed', function (array $data): void {
    $this->user->permissions()->attach([$this->token->getKey(), $this->web->getKey()]);

    UpdateUserPermissions::make([
        'user_id' => $this->user->getKey(),
        'permissions' => [$this->{$data['permission']}->getKey()],
        ...$data['mode'],
    ])->validate()->execute();

    expect(directPermissionIds())->toBe([$this->web->getKey()]);
})->with([
    'sync' => [['permission' => 'web', 'mode' => ['sync' => true]]],
    'revoke' => [['permission' => 'token', 'mode' => ['give' => false]]],
]);

test('revoking a permission of a foreign guard the user does not hold changes nothing', function (): void {
    $this->user->givePermissionTo($this->web);

    UpdateUserPermissions::make([
        'user_id' => $this->user->getKey(),
        'permissions' => [$this->token->getKey()],
        'give' => false,
    ])->validate()->execute();

    expect(directPermissionIds())->toBe([$this->web->getKey()]);
});

test('sync keeps a held permission sent as a signed string', function (): void {
    $this->user->givePermissionTo($this->web);

    UpdateUserPermissions::make([
        'user_id' => $this->user->getKey(),
        'permissions' => ['+' . $this->web->getKey()],
        'sync' => true,
    ])->validate()->execute();

    expect(directPermissionIds())->toBe([$this->web->getKey()]);
});
