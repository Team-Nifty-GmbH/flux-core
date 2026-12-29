<?php

use FluxErp\Actions\User\UpdateUser;
use FluxErp\Livewire\Settings\UserEdit;
use FluxErp\Models\Language;
use FluxErp\Models\Permission;
use FluxErp\Models\Role;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

test('can save user', function (): void {
    $user = User::factory()
        ->for(Language::factory())
        ->create();

    /** @var Testable $component */
    $component = Livewire::actingAs($this->user)
        ->test(UserEdit::class, ['user' => $user])
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSet('isSuperAdmin', false)
        ->assertSet('userForm.id', $user->id)
        ->assertSet('userForm.firstname', $user->firstname)
        ->assertSet('userForm.lastname', $user->lastname)
        ->assertSet('userForm.email', $user->email)
        ->assertSet('userForm.user_code', $user->user_code)
        ->assertSet('userForm.is_active', $user->is_active)
        ->assertSet('userForm.password', null);

    $component->set('userForm.firstname', $newFirstName = Str::uuid()->toString())
        ->set('userForm.password', 'invalid')
        ->call('save')
        ->assertHasErrors(['userForm.password']);
    expect(count($component->errors()->messages()['userForm.password'] ?? []))->toEqual(4);

    $component
        ->set('userForm.password', 'Password123!')
        ->call('save')
        ->assertHasErrors(['userForm.password'])
        ->set('userForm.password_confirmation', 'Password123!')
        ->call('save')
        ->assertHasNoErrors()
        ->assertToastNotification(type: 'success');

    expect($user->fresh()->firstname)->toEqual($newFirstName);
    $this->assertNotEquals($user->password, $user->fresh()->password);
});

test('renders successfully', function (): void {
    Livewire::actingAs($this->user)
        ->test(UserEdit::class, ['user' => $this->user])
        ->assertOk();
});

function userWithTwoFactor(): User
{
    $user = User::factory()
        ->for(Language::factory())
        ->create();
    $user->createTwoFactorAuth();
    $user->confirmTwoFactorAuth($user->makeTwoFactorCode());

    return $user;
}

test('reset two factor requires the update permission', function (): void {
    $user = userWithTwoFactor();
    Permission::findOrCreate('action.' . UpdateUser::name(), 'web');

    Livewire::actingAs($this->user)
        ->test(UserEdit::class, ['user' => $user])
        ->call('resetTwoFactor')
        ->assertOk()
        ->assertToastNotification(type: 'error');

    expect($user->fresh()->hasTwoFactorEnabled())->toBeTrue();
});

test('reset two factor disables it with the update permission', function (): void {
    $user = userWithTwoFactor();
    $this->user->givePermissionTo(
        Permission::findOrCreate('action.' . UpdateUser::name(), 'web')
    );

    Livewire::actingAs($this->user)
        ->test(UserEdit::class, ['user' => $user])
        ->call('resetTwoFactor')
        ->assertOk()
        ->assertToastNotification(type: 'success');

    expect($user->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

test('saves permissions of both guards together with roles and tenants', function (): void {
    $user = User::factory()
        ->for(Language::factory())
        ->create();
    $web = Permission::findOrCreate('test.orders', 'web');
    $sanctum = Permission::findOrCreate('test.orders', 'sanctum');
    $user->givePermissionTo(collect([$web, $sanctum]));
    $role = Role::findOrCreate('Test Role', 'web');
    $tenant = Tenant::factory()->create();

    Livewire::actingAs($this->user)
        ->test(UserEdit::class, ['user' => $user])
        ->set('userForm.roles', [$role->getKey()])
        ->set('userForm.tenants', [$tenant->getKey()])
        ->call('save')
        ->assertOk()
        ->assertHasNoErrors();

    $user = $user->fresh();
    expect($user->permissions->modelKeys())->toEqualCanonicalizing([$web->getKey(), $sanctum->getKey()])
        ->and($user->roles->modelKeys())->toBe([$role->getKey()])
        ->and($user->tenants->modelKeys())->toBe([$tenant->getKey()]);
});

test('reports rejected permissions and still saves roles and tenants', function (): void {
    $user = User::factory()
        ->for(Language::factory())
        ->create();
    $web = Permission::findOrCreate('test.orders', 'web');
    $token = Permission::findOrCreate('test.orders', 'token');
    $user->givePermissionTo($web);
    $role = Role::findOrCreate('Test Role', 'web');
    $tenant = Tenant::factory()->create();

    Livewire::actingAs($this->user)
        ->test(UserEdit::class, ['user' => $user])
        ->set('userForm.permissions', [$token->getKey()])
        ->set('userForm.roles', [$role->getKey()])
        ->set('userForm.tenants', [$tenant->getKey()])
        ->call('save')
        ->assertOk()
        ->assertToastNotification(type: 'error');

    $user = $user->fresh();
    expect($user->permissions->modelKeys())->toBe([$web->getKey()])
        ->and($user->roles->modelKeys())->toBe([$role->getKey()])
        ->and($user->tenants->modelKeys())->toBe([$tenant->getKey()]);
});

test('reports rejected roles and tenants', function (string $property): void {
    $user = User::factory()
        ->for(Language::factory())
        ->create();

    Livewire::actingAs($this->user)
        ->test(UserEdit::class, ['user' => $user])
        ->set($property, [PHP_INT_MAX])
        ->call('save')
        ->assertOk()
        ->assertToastNotification(type: 'error');

    expect($user->roles()->doesntExist())->toBeTrue()
        ->and($user->tenants()->doesntExist())->toBeTrue();
})->with(['userForm.roles', 'userForm.tenants']);
