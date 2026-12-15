<?php

namespace FluxErp\Actions\Role;

use FluxErp\Actions\FluxAction;
use FluxErp\Facades\RoleTemplate;
use FluxErp\Models\Permission;
use FluxErp\Models\Role;
use FluxErp\Rulesets\Role\CreateRoleFromTemplateRuleset;

class CreateRoleFromTemplate extends FluxAction
{
    public static function models(): array
    {
        return [Role::class];
    }

    public static function name(): string
    {
        return 'role.create-from-template';
    }

    protected function getRulesets(): string|array
    {
        return CreateRoleFromTemplateRuleset::class;
    }

    public function performAction(): Role
    {
        $names = RoleTemplate::get($this->getData('template'))['permissions'];

        $permissions = resolve_static(Permission::class, 'query')
            ->where('guard_name', 'web')
            ->whereIn('name', $names)
            ->pluck('id', 'name');

        return CreateRole::make([
            'name' => $this->getData('name'),
            'guard_name' => 'web',
            'has_sanctum_mirror' => true,
            'permissions' => $permissions
                ->merge(
                    resolve_static(Permission::class, 'query')
                        ->where('guard_name', 'sanctum')
                        ->whereIn('name', array_diff($names, $permissions->keys()->all()))
                        ->pluck('id', 'name')
                )
                ->values()
                ->all(),
        ])
            ->validate()
            ->execute();
    }

    protected function prepareForValidation(): void
    {
        $this->data['name'] ??= RoleTemplate::get($this->getData('template') ?? '')['name'] ?? null;
    }
}
