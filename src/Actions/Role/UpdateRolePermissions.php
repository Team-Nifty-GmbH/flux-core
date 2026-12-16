<?php

namespace FluxErp\Actions\Role;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Role;
use FluxErp\Rulesets\Role\UpdateRolePermissionsRuleset;

class UpdateRolePermissions extends FluxAction
{
    public static function models(): array
    {
        return [Role::class];
    }

    public static function name(): string
    {
        return 'role.update-permissions';
    }

    protected function getRulesets(): string|array
    {
        return UpdateRolePermissionsRuleset::class;
    }

    protected function boot(array $data): void
    {
        parent::boot($data);
        $this->setData($this->data ? array_merge(['give' => true], $this->data) : []);
    }

    public function performAction(): array
    {
        $role = resolve_static(Role::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        $sanctumOnlyPermissions = $role->sanctumOnlyPermissionIds($this->getData('permissions'));
        $permissions = array_diff($this->getData('permissions'), $sanctumOnlyPermissions);

        if ($this->getData('give')) {
            $role->givePermissionTo($permissions);
        } else {
            foreach ($permissions as $permission) {
                $role->revokePermissionTo($permission);
            }
        }

        $role->syncSanctumMirror();

        if ($sanctumOnlyPermissions) {
            $mirror = $role->sanctumMirror();
            $this->getData('give')
                ? $mirror->givePermissionTo($sanctumOnlyPermissions)
                : $mirror->revokePermissionTo($sanctumOnlyPermissions);
        }

        return $role->permissions->toArray();
    }
}
