<?php

namespace FluxErp\Actions\Role;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Role;
use FluxErp\Rulesets\Role\UpdateRoleRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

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
            ->whereKey($this->getData('id'))
            ->first();

        $previouslyMirrored = $role->mirrorsToSanctum();

        $role->fill($this->data);
        $role->save();

        if ($previouslyMirrored && ! $role->mirrorsToSanctum()) {
            $role->deleteSanctumMirror();
        } elseif ($role->wasChanged('name')) {
            $role->sanctumMirror()?->update(['name' => $role->name]);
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

    protected function validateData(): void
    {
        parent::validateData();

        $role = resolve_static(Role::class, 'query')
            ->whereKey($this->getData('id'))
            ->first()
            ->fill(Arr::only($this->getData(), ['name', 'has_sanctum_mirror']));

        if (
            $role->mirrorsToSanctum()
            && resolve_static(Role::class, 'query')
                ->where(fn (Builder $query) => $query
                    ->whereNull('parent_id')
                    ->orWhere('parent_id', '!=', $role->getKey())
                )
                ->where('name', $role->name)
                ->where('guard_name', 'sanctum')
                ->exists()
        ) {
            throw ValidationException::withMessages([
                $role->isDirty('has_sanctum_mirror') ? 'has_sanctum_mirror' : 'name' => [
                    __('A role with this name already exists for API clients.'),
                ],
            ])
                ->errorBag('updateRole');
        }
    }
}
