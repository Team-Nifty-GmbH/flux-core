<?php

namespace FluxErp\Actions\Role;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Role;
use FluxErp\Rulesets\Role\CreateRoleRuleset;
use Illuminate\Database\Eloquent\Model;

class CreateRole extends FluxAction
{
    public static function models(): array
    {
        return [Role::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateRoleRuleset::class;
    }

    public function performAction(): Model
    {
        $role = resolve_static(Role::class, 'create', [$this->data]);
        $permissions = $this->getData('permissions') ?? [];
        $sanctumOnlyPermissions = $role->sanctumOnlyPermissionIds($permissions);

        if ($permissions = array_diff($permissions, $sanctumOnlyPermissions)) {
            $role->givePermissionTo($permissions);
        }

        if ($users = $this->getData('users')) {
            $role->users()->attach($users);
        }

        $role->syncSanctumMirror($sanctumOnlyPermissions);

        return $role->fresh()->load('permissions');
    }

    protected function prepareForValidation(): void
    {
        $this->data['guard_name'] = $this->data['guard_name'] ?? array_keys(config('auth.guards'))[0];
    }
}
