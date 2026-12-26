<?php

namespace FluxErp\Actions\Permission;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Permission;
use FluxErp\Models\User;
use FluxErp\Rulesets\Permission\UpdateUserPermissionRuleset;
use Illuminate\Validation\ValidationException;

class UpdateUserPermissions extends FluxAction
{
    public static function models(): array
    {
        return [User::class];
    }

    public static function name(): string
    {
        return 'user.update-permissions';
    }

    protected function getRulesets(): string|array
    {
        return UpdateUserPermissionRuleset::class;
    }

    protected function boot(array $data): void
    {
        parent::boot($data);
        $this->data = $this->data ? array_merge(['give' => true, 'sync' => false], $this->data) : [];
    }

    public function performAction(): array
    {
        $user = resolve_static(User::class, 'query')
            ->whereKey($this->getData('user_id'))
            ->first();
        $permissions = array_map('intval', $this->getData('permissions'));

        if ($this->getData('sync')) {
            $user->permissions()->sync($permissions);
        } elseif ($this->getData('give')) {
            $user->permissions()->syncWithoutDetaching($permissions);
        } else {
            $user->permissions()->detach($permissions);
        }

        return $user->permissions->toArray();
    }

    protected function validateData(): void
    {
        parent::validateData();

        if (! $this->getData('sync') && ! $this->getData('give')) {
            return;
        }

        $heldPermissions = resolve_static(User::class, 'query')
            ->whereKey($this->getData('user_id'))
            ->first()
            ->permissions()
            ->pluck('permissions.id');

        $foreignPermissions = resolve_static(Permission::class, 'query')
            ->whereKey($this->getData('permissions'))
            ->whereKeyNot($heldPermissions)
            ->whereNotIn('guard_name', resolve_static(User::class, 'guardNames'))
            ->get(['name', 'guard_name']);

        if ($foreignPermissions->isNotEmpty()) {
            throw ValidationException::withMessages([
                'permissions' => $foreignPermissions
                    ->map(fn (Permission $permission) => __(
                        'The permission :name (:guard) cannot be assigned to users.',
                        ['name' => $permission->name, 'guard' => $permission->guard_name]
                    ))
                    ->all(),
            ])
                ->errorBag('updateUserPermissions');
        }
    }
}
