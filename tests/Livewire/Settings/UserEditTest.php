<?php

use FluxErp\Actions\User\UpdateUser;
use FluxErp\Livewire\Settings\UserEdit;
use FluxErp\Models\Language;
use FluxErp\Models\Permission;
use FluxErp\Models\Role;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use Illuminate\Support\Facades\Context;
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

test('points out a user without role and tenant until both are saved', function (): void {
    $user = User::factory()
        ->for(Language::factory())
        ->create();
    $role = Role::findOrCreate('Test Role', 'web');
    $tenants = Tenant::factory()->count(2)->create();
    $noRole = __('This user has no role and no permissions yet.');
    $allTenants = __('This user has no tenant and therefore sees the data of all tenants.');

    Livewire::actingAs($this->user)
        ->test(UserEdit::class, ['user' => $user])
        ->assertSee($noRole)
        ->assertSee($allTenants)
        ->set('userForm.roles', [$role->getKey()])
        ->set('userForm.tenants', [$tenants->first()->getKey()])
        ->assertSee($noRole)
        ->assertSee($allTenants)
        ->call('save')
        ->assertHasNoErrors()
        ->assertDontSee($noRole)
        ->assertDontSee($allTenants);
});

test('does not mention tenants when there is only one', function (): void {
    $user = User::factory()
        ->for(Language::factory())
        ->create();
    Tenant::query()->whereKeyNot(Tenant::query()->value('id'))->delete();

    Livewire::actingAs($this->user)
        ->test(UserEdit::class, ['user' => $user])
        ->assertDontSee(__('This user has no tenant and therefore sees the data of all tenants.'));
});

test('does not claim a missing role for a user with a direct permission', function (): void {
    $user = User::factory()
        ->for(Language::factory())
        ->create();
    $user->givePermissionTo(Permission::findOrCreate('test.orders', 'web'));

    Livewire::actingAs($this->user)
        ->test(UserEdit::class, ['user' => $user])
        ->assertDontSee(__('This user has no role and no permissions yet.'));
});

test('judges the tenants of a user independent of the tenants of the operator', function (bool $hasTenant): void {
    $user = User::factory()
        ->for(Language::factory())
        ->create();
    [$own, $foreign] = Tenant::factory()->count(2)->create();
    $this->user->tenants()->sync([$own->getKey()]);
    $user->tenants()->sync($hasTenant ? [$foreign->getKey()] : []);
    Context::forget('user_tenant_ids');
    $hint = __('This user has no tenant and therefore sees the data of all tenants.');

    $component = Livewire::actingAs($this->user)
        ->test(UserEdit::class, ['user' => $user]);

    $hasTenant ? $component->assertDontSee($hint) : $component->assertSee($hint);
})->with([
    'user in a tenant the operator cannot see' => [true],
    'user without a tenant' => [false],
]);
