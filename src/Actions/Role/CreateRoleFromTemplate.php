<?php

namespace FluxErp\Actions\Role;

use FluxErp\Actions\FluxAction;
use FluxErp\Facades\RoleTemplate;
use FluxErp\Models\Permission;
use FluxErp\Models\Role;
use FluxErp\Rulesets\Role\CreateRoleFromTemplateRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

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
        $patterns = RoleTemplate::get($this->getData('template'))['permissions'];

        $permissions = $this->matching('web', $patterns);

        return CreateRole::make([
            'name' => $this->getData('name'),
            'guard_name' => 'web',
            'has_sanctum_mirror' => true,
            'permissions' => $permissions
                ->merge(
                    $this->matching('sanctum', $patterns)
                        ->diffKeys($permissions)
                )
                ->values()
                ->all(),
        ])
            ->validate()
            ->execute();
    }

    /**
     * Permission ids by name for exact names and patterns ending in *, e.g.
     * action.transaction.*.
     */
    protected function matching(string $guard, array $patterns): Collection
    {
        return resolve_static(Permission::class, 'query')
            ->where('guard_name', $guard)
            ->where(function (Builder $query) use ($patterns): void {
                foreach ($patterns as $pattern) {
                    str_ends_with($pattern, '*')
                        ? $query->orWhereLike('name', addcslashes(Str::beforeLast($pattern, '*'), '%_\\') . '%')
                        : $query->orWhere('name', $pattern);
                }
            })
            ->pluck('id', 'name');
    }

    protected function prepareForValidation(): void
    {
        $name = RoleTemplate::get($this->getData('template') ?? '')['name'] ?? null;
        $this->data['name'] ??= $name ? __($name) : null;
    }
}
