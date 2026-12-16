<?php

namespace FluxErp\Actions\Role;

use FluxErp\Actions\FluxAction;
use FluxErp\Facades\RoleTemplate;
use FluxErp\Models\Language;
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
        return 'role.create_from_template';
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
     * action.transaction.*. A leading ! excludes, e.g. "*" with "!action.aos_*".
     */
    protected function matching(string $guard, array $patterns): Collection
    {
        [$excludes, $includes] = collect($patterns)
            ->partition(fn (string $pattern): bool => str_starts_with($pattern, '!'));

        $where = fn (string $pattern): array => str_ends_with($pattern, '*')
            ? ['like', addcslashes(Str::beforeLast($pattern, '*'), '%_\\') . '%']
            : ['=', $pattern];

        return resolve_static(Permission::class, 'query')
            ->where('guard_name', $guard)
            ->where(function (Builder $query) use ($includes, $where): void {
                foreach ($includes as $pattern) {
                    $query->orWhere('name', ...$where($pattern));
                }
            })
            ->where(function (Builder $query) use ($excludes, $where): void {
                foreach ($excludes as $pattern) {
                    [$operator, $value] = $where(Str::after($pattern, '!'));
                    $query->where('name', $operator === 'like' ? 'not like' : '!=', $value);
                }
            })
            ->pluck('id', 'name');
    }

    /**
     * Without a name the role takes the template name in the default language of the
     * instance, so the same template gives the same role whoever creates it.
     */
    protected function prepareForValidation(): void
    {
        $name = data_get(RoleTemplate::get($this->getData('template') ?? ''), 'name');

        $this->data['name'] ??= $name
            ? __($name, locale: resolve_static(Language::class, 'default')?->language_code)
            : null;
    }
}
