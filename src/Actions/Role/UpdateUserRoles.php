<?php

namespace FluxErp\Actions\Role;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Role;
use FluxErp\Models\User;
use FluxErp\Rulesets\Role\UpdateUserRolesRuleset;

class UpdateUserRoles extends FluxAction
{
    public static function models(): array
    {
        return [Role::class, User::class];
    }

    public static function name(): string
    {
        return 'user.update-roles';
    }

    protected function getRulesets(): string|array
    {
        return UpdateUserRolesRuleset::class;
    }

    protected function boot(array $data): void
    {
        parent::boot($data);
        $this->data = $this->data ? array_merge(['assign' => true], $this->data) : [];
    }

    public function performAction(): array
    {
        $user = resolve_static(User::class, 'query')
            ->whereKey($this->getData('user_id'))
            ->first();
        $roles = Role::query()
            ->whereKey($this->getData('roles'))
            ->get();
        $mirroredRoles = $user->roles()
            ->where('has_sanctum_mirror', true)
            ->pluck('roles.id')
            ->merge($roles->where('has_sanctum_mirror', true)->modelKeys());

        if ($this->getData('sync')) {
            $user->syncRoles($roles);
        } elseif ($this->getData('assign')) {
            $user->assignRole($roles);
        } else {
            foreach ($roles as $role) {
                $user->removeRole($role);
            }
        }

        resolve_static(Role::class, 'query')
            ->whereKey($mirroredRoles)
            ->get()
            ->each(fn (Role $role) => $role->syncSanctumMirror());

        return $user->fresh()->roles->toArray();
    }
}
