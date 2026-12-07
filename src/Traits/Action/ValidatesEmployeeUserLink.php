<?php

namespace FluxErp\Traits\Action;

use FluxErp\Models\Scopes\UserTenantScope;
use FluxErp\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

trait ValidatesEmployeeUserLink
{
    protected function validateUserLink(int $tenantId, string $errorBag, ?int $userId = null): void
    {
        $userId ??= $this->getData('user_id');

        if (! $userId) {
            return;
        }

        $belongsToTenant = resolve_static(User::class, 'query')
            ->withoutGlobalScope(UserTenantScope::class)
            ->whereKey($userId)
            ->where(fn (Builder $query) => $query
                ->whereDoesntHave('tenants', fn (Builder $query) => $query
                    ->withoutGlobalScope(UserTenantScope::class)
                )
                ->orWhereHas('tenants', fn (Builder $query) => $query
                    ->withoutGlobalScope(UserTenantScope::class)
                    ->whereKey($tenantId)
                )
            )
            ->exists();

        if ($belongsToTenant) {
            return;
        }

        throw ValidationException::withMessages([
            'user_id' => ['The selected user does not belong to the tenant of this employee.'],
        ])
            ->errorBag($errorBag);
    }
}
