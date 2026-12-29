<?php

namespace FluxErp\Actions\User;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Scopes\UserTenantScope;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use FluxErp\Rulesets\User\UpdateUserTenantsRuleset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class UpdateUserTenants extends FluxAction
{
    public static function models(): array
    {
        return [User::class];
    }

    public static function name(): string
    {
        return 'user.update-tenants';
    }

    protected function getRulesets(): string|array
    {
        return UpdateUserTenantsRuleset::class;
    }

    public function performAction(): Model
    {
        $user = resolve_static(User::class, 'query')
            ->whereKey($this->getData('user_id'))
            ->lockForUpdate()
            ->first();

        $user->tenants()->sync($this->resolveTenants($user));

        return $user;
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->resolveTenants(
            resolve_static(User::class, 'query')
                ->whereKey($this->getData('user_id'))
                ->first()
        );
    }

    protected function resolveTenants(User $user): array
    {
        $selectedTenants = array_map('intval', $this->getData('tenants'));
        $assignedTenants = $user->tenants()
            ->withoutGlobalScope(UserTenantScope::class)
            ->withTrashed()
            ->get(['tenants.id', 'tenants.deleted_at']);
        $keptTenants = $assignedTenants->whereNotIn(
            'id',
            resolve_static(Tenant::class, 'query')
                ->whereKey($assignedTenants->modelKeys())
                ->pluck('id')
        );

        if (
            ! $selectedTenants
            && $assignedTenants->whereNull('deleted_at')->isNotEmpty()
            && $keptTenants->whereNull('deleted_at')->isEmpty()
            && $this->isRestrictedToTenants()
        ) {
            throw ValidationException::withMessages([
                'tenants' => [
                    'The last tenant of a user cannot be removed. Please select at least one tenant.',
                ],
            ])
                ->errorBag('updateUserTenants');
        }

        return array_merge($selectedTenants, $keptTenants->modelKeys());
    }

    protected function isRestrictedToTenants(): bool
    {
        $operator = auth()->user();

        return $operator instanceof User
            && $operator->tenants()
                ->withoutGlobalScope(UserTenantScope::class)
                ->exists();
    }
}
