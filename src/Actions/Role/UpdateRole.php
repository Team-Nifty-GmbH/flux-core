<?php

namespace FluxErp\Actions\Role;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Role;
use FluxErp\Rulesets\Role\UpdateRoleRuleset;
use Illuminate\Database\Eloquent\Model;

class UpdateRole extends FluxAction
{
    public static function models(): array
    {
        return [Role::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateRoleRuleset::class;
    }

    public function performAction(): Model
    {
        $role = resolve_static(Role::class, 'query')
            ->whereKey($this->data['id'])
            ->first();

        $previousName = $role->name;
        $previouslyMirrored = $role->mirrorsToSanctum();

        $role->fill($this->data);
        $role->save();

        if ($previouslyMirrored && ! $role->mirrorsToSanctum()) {
            $role->deleteSanctumMirror($previousName);
        } elseif ($previouslyMirrored && $previousName !== $role->name) {
            $role->sanctumMirror($previousName)?->update(['name' => $role->name]);
        }

        $sanctumOnlyPermissions = null;
        if (! is_null($permissions = $this->getData('permissions'))) {
            $sanctumOnlyPermissions = $role->sanctumOnlyPermissionIds($permissions);
            $role->syncPermissions(array_diff($permissions, $sanctumOnlyPermissions));
        }

        if (! is_null($users = $this->getData('users'))) {
            $role->users()->sync($users);
        }

        $role->syncSanctumMirror($sanctumOnlyPermissions);

        return $role->withoutRelations()->fresh();
    }

    protected function prepareForValidation(): void
    {
        // The guard of a role never changes, has_sanctum_mirror is validated against it.
        $this->data['guard_name'] = resolve_static(Role::class, 'query')
            ->whereKey($this->getData('id'))
            ->value('guard_name');
    }
}
