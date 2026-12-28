<?php

namespace FluxErp\Livewire\Settings;

use FluxErp\Actions\Role\CreateRole;
use FluxErp\Actions\Role\CreateRoleFromTemplate;
use FluxErp\Actions\Role\DeleteRole;
use FluxErp\Actions\Role\UpdateRole;
use FluxErp\Facades\RoleTemplate;
use FluxErp\Livewire\DataTables\RoleList;
use FluxErp\Livewire\Forms\RoleForm;
use FluxErp\Models\Permission;
use FluxErp\Models\Role;
use FluxErp\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Renderless;
use Spatie\Permission\Exceptions\UnauthorizedException;
use TeamNiftyGmbH\DataTable\Htmlables\DataTableButton;

class Permissions extends RoleList
{
    public ?string $includeBefore = 'flux::livewire.settings.permissions';

    public array $permissions = [];

    public RoleForm $roleForm;

    public ?string $roleTemplate = null;

    public ?string $roleTemplateName = null;

    protected function getTableActions(): array
    {
        return [
            DataTableButton::make()
                ->text(__('Create'))
                ->color('indigo')
                ->icon('plus')
                ->attributes([
                    'wire:click' => 'edit()',
                ])
                ->when(resolve_static(CreateRole::class, 'canPerformAction', [false])),
            DataTableButton::make()
                ->text(__('From template'))
                ->color('indigo')
                ->icon('document-duplicate')
                ->attributes([
                    'x-on:click' => '$tsui.open.modal(\'create-role-from-template-modal\')',
                ])
                ->when(
                    RoleTemplate::all()
                    && resolve_static(CreateRoleFromTemplate::class, 'canPerformAction', [false])
                ),
        ];
    }

    protected function getRowActions(): array
    {
        return [
            DataTableButton::make()
                ->text(__('Assign users'))
                ->color('indigo')
                ->attributes([
                    'wire:click' => 'editUsers(record.id)',
                ])
                ->when(resolve_static(UpdateRole::class, 'canPerformAction', [false])),
            DataTableButton::make()
                ->text(__('Edit permissions'))
                ->color('indigo')
                ->attributes([
                    'x-cloak' => true,
                    'x-show' => 'record.name !== \'Super Admin\'',
                    'wire:click' => 'edit(record.id)',
                ])
                ->when(resolve_static(UpdateRole::class, 'canPerformAction', [false])),
            DataTableButton::make()
                ->text(__('Delete'))
                ->color('red')
                ->attributes([
                    'x-cloak' => true,
                    'x-show' => 'record.name !== \'Super Admin\'',
                    'wire:click' => 'delete(record.id)',
                    'wire:flux-confirm.type.error' => __('wire:confirm.delete', ['model' => __('Role')]),
                ])
                ->when(resolve_static(DeleteRole::class, 'canPerformAction', [false])),
        ];
    }

    #[Renderless]
    public function createFromTemplate(): bool
    {
        try {
            CreateRoleFromTemplate::make([
                'template' => $this->roleTemplate,
                'name' => $this->roleTemplateName,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->reset('roleTemplate', 'roleTemplateName');
        $this->loadData();

        return true;
    }

    #[Renderless]
    public function delete(Role $role): bool
    {
        $this->roleForm->reset();
        $this->roleForm->fill($role);

        try {
            $this->roleForm->delete();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->roleForm);

            return false;
        }

        $this->loadData();

        return true;
    }

    #[Renderless]
    public function edit(?Role $role, string $modal = 'edit-role-permissions-modal'): void
    {
        $this->roleForm->reset();
        if (! is_null($role)) {
            $this->roleForm->fill($role);
        }

        $this->permissions = $this->getPermissionTree();

        $this->js(<<<JS
            \$tsui.open.modal('$modal');
        JS);
    }

    #[Renderless]
    public function editUsers(Role $role): void
    {
        $this->edit($role, 'edit-role-users-modal');
    }

    #[Renderless]
    public function getPermissionTree(): array
    {
        $permissions = Permission::query()
            ->where('guard_name', $this->roleForm->guard_name)
            ->pluck('id', 'name')
            ->toArray();

        // A role mirrored to sanctum also grants the permissions that exist there only.
        if ($this->roleForm->has_sanctum_mirror && $this->roleForm->guard_name !== 'sanctum') {
            $permissions = array_merge(
                $permissions,
                Permission::query()
                    ->where('guard_name', 'sanctum')
                    ->whereNotIn('name', array_keys($permissions))
                    ->pluck('id', 'name')
                    ->toArray()
            );
        }

        return $this->preparePermissions(Arr::undotToTree(
            array: $permissions,
            translate: fn (string $key) => $key === 'get' ? __('permission.get') : __(Str::headline($key))
        ));
    }

    #[Renderless]
    public function save(): bool
    {
        try {
            $this->roleForm->save();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->roleForm);

            return false;
        }

        $this->loadData();

        return true;
    }

    public function updatedRoleTemplate(): void
    {
        $name = data_get(RoleTemplate::get($this->roleTemplate ?? ''), 'name');

        $this->roleTemplateName = $name ? __($name) : null;
    }

    protected function getViewData(): array
    {
        return array_merge(
            parent::getViewData(),
            [
                'guards' => array_keys(config('auth.guards')),
                'roleTemplates' => collect(RoleTemplate::all())
                    ->map(fn (array $template, string $key): array => [
                        'value' => $key,
                        'label' => __(data_get($template, 'name')),
                        'description' => ($description = data_get($template, 'description'))
                            ? __($description)
                            : null,
                    ])
                    ->values()
                    ->all(),
                'users' => resolve_static(User::class, 'query')
                    ->where('is_active', true)
                    ->get(['id', 'name'])
                    ->toArray(),
            ]
        );
    }

    protected function preparePermissions(array $tree, array $parent = []): array
    {
        foreach ($tree as $key => &$value) {
            $label = data_get($value, 'label', '');
            $label = is_array($label) ? implode(' ', $label) : $label;

            if ($parent) {
                $parentPath = data_get($parent, 'path', '');
                $parentPath = is_array($parentPath) ? implode(' -> ', $parentPath) : $parentPath;
                data_set($tree, $key . '.path', $parentPath . ' -> ' . $label);
            } else {
                data_set($tree, $key . '.path', $label);
            }

            if ($children = data_get($value, 'children')) {
                $value['children'] = $this->preparePermissions($children, $value);
            }
        }

        return $tree;
    }
}
