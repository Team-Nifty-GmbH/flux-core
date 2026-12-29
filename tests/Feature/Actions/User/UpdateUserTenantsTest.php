<?php

use FluxErp\Actions\User\UpdateUserTenants;
use FluxErp\Models\Language;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    [$this->first, $this->second, $this->other] = Tenant::factory()->count(3)->create();
    $this->edited = User::factory()
        ->for(Language::factory())
        ->create();
});

function assignTenants(User $user, Tenant ...$tenants): void
{
    $user->tenants()->sync(array_map(fn (Tenant $tenant) => $tenant->getKey(), $tenants));
    Context::forget('user_tenant_ids');
}

function savedTenantIds(User $user): array
{
    return DB::table('tenant_user')
        ->where('user_id', $user->getKey())
        ->orderBy('tenant_id')
        ->pluck('tenant_id')
        ->all();
}

function saveTenants(User $user, Tenant ...$tenants): void
{
    UpdateUserTenants::make([
        'user_id' => $user->getKey(),
        'tenants' => array_map(fn (Tenant $tenant) => $tenant->getKey(), $tenants),
    ])->validate()->execute();
}

test('keeps assignments outside of the own tenants', function (): void {
    assignTenants($this->user, $this->first, $this->second);
    assignTenants($this->edited, $this->first, $this->other);

    saveTenants($this->edited, $this->second);

    expect(savedTenantIds($this->edited))->toBe([$this->second->getKey(), $this->other->getKey()]);
});

test('keeps assignments when no tenant is given', function (): void {
    assignTenants($this->user, $this->first);
    assignTenants($this->edited, $this->first, $this->other);

    saveTenants($this->edited);

    expect(savedTenantIds($this->edited))->toBe([$this->other->getKey()]);
});

test('rejects a tenant outside of the own tenants', function (): void {
    assignTenants($this->user, $this->first);
    assignTenants($this->edited, $this->first);

    UpdateUserTenants::assertValidationErrors([
        'user_id' => $this->edited->getKey(),
        'tenants' => [$this->first->getKey(), $this->other->getKey()],
    ], 'tenants.1');

    expect(savedTenantIds($this->edited))->toBe([$this->first->getKey()]);
});

test('rejects removing the last tenant', function (): void {
    assignTenants($this->user, $this->first);
    assignTenants($this->edited, $this->first);

    UpdateUserTenants::assertValidationErrors([
        'user_id' => $this->edited->getKey(),
        'tenants' => [],
    ], 'tenants');

    expect(savedTenantIds($this->edited))->toBe([$this->first->getKey()]);
});

test('a user without tenants can still be saved without tenants', function (): void {
    assignTenants($this->user, $this->first);

    saveTenants($this->edited);

    expect(savedTenantIds($this->edited))->toBe([]);
});

test('someone without own tenants sets exactly the given tenants', function (): void {
    assignTenants($this->edited, $this->first, $this->other);

    saveTenants($this->edited, $this->second);
    expect(savedTenantIds($this->edited))->toBe([$this->second->getKey()]);

    saveTenants($this->edited);
    expect(savedTenantIds($this->edited))->toBe([]);
});

test('checks the last tenant again when saving', function (): void {
    assignTenants($this->user, $this->first);
    assignTenants($this->edited, $this->first, $this->other);

    $action = UpdateUserTenants::make([
        'user_id' => $this->edited->getKey(),
        'tenants' => [],
    ])->validate();

    assignTenants($this->edited, $this->first);

    expect(fn () => $action->execute())->toThrow(ValidationException::class)
        ->and(savedTenantIds($this->edited))->toBe([$this->first->getKey()]);
});

test('keeps assignments to deleted tenants without counting them', function (): void {
    assignTenants($this->user, $this->first, $this->second);
    assignTenants($this->edited, $this->first, $this->other);
    $this->other->delete();

    UpdateUserTenants::assertValidationErrors([
        'user_id' => $this->edited->getKey(),
        'tenants' => [],
    ], 'tenants');

    saveTenants($this->edited, $this->second);

    expect(savedTenantIds($this->edited))->toBe([$this->second->getKey(), $this->other->getKey()]);
});
