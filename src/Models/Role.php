<?php

namespace FluxErp\Models;

use FluxErp\Traits\Model\Filterable;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasWidgets;
use FluxErp\Traits\Model\Notifiable;
use FluxErp\Traits\Model\ResolvesRelationsThroughContainer;
use FluxErp\Traits\Scout\Searchable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\Permission\Models\Role as SpatieRole;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class Role extends SpatieRole implements InteractsWithDataTables
{
    use Filterable, HasPackageFactory, HasWidgets, Notifiable, ResolvesRelationsThroughContainer, Searchable;

    protected $guarded = [
        'id',
    ];

    protected $hidden = ['pivot'];

    protected static function booted(): void
    {
        static::deleted(function (Role $role): void {
            $role->widgets()
                ->delete();
        });
    }

    protected function casts(): array
    {
        return [
            'has_sanctum_mirror' => 'boolean',
        ];
    }

    // Relations
    public function users(): BelongsToMany
    {
        return $this->morphedByMany(
            User::class,
            'model',
            config('permission.table_names.model_has_roles'),
            config('permission.column_names.role_pivot_key'),
            config('permission.column_names.model_morph_key')
        );
    }

    // Public methods
    public function deleteSanctumMirror(): void
    {
        $this->sanctumMirror()?->delete();
    }

    public function getAvatarUrl(): ?string
    {
        return route('icons', ['name' => 'users']);
    }

    public function getDescription(): ?string
    {
        return null;
    }

    public function getLabel(): ?string
    {
        return $this->name;
    }

    public function getUrl(): ?string
    {
        return null;
    }

    public function mirrorsToSanctum(): bool
    {
        return $this->has_sanctum_mirror && $this->guard_name !== 'sanctum';
    }

    public function notify($instance): void
    {
        foreach ($this->users as $user) {
            $user->notify($instance);
        }
    }

    public function notifyNow($instance, ?array $channels = null): void
    {
        foreach ($this->users as $user) {
            $user->notifyNow($instance, $channels);
        }
    }

    public function sanctumMirror(): ?static
    {
        return static::query()
            ->where('parent_id', $this->getKey())
            ->where('guard_name', 'sanctum')
            ->first();
    }

    public function sanctumMirrorNameTaken(): bool
    {
        return static::query()
            ->where(fn (Builder $query) => $query
                ->whereNull('parent_id')
                ->orWhere('parent_id', '!=', $this->getKey())
            )
            ->where('name', $this->name)
            ->where('guard_name', 'sanctum')
            ->exists();
    }

    /**
     * The ids among $permissionIds that this role cannot hold itself but its sanctum
     * mirror can, e.g. permissions that only exist for API clients. Empty for a role
     * without a mirror.
     */
    public function sanctumOnlyPermissionIds(array $permissionIds): array
    {
        if (! $this->mirrorsToSanctum() || ! $permissionIds) {
            return [];
        }

        return resolve_static(Permission::class, 'query')
            ->whereKey($permissionIds)
            ->where('guard_name', 'sanctum')
            ->pluck('id')
            ->all();
    }

    /**
     * Brings the sanctum role linked to this one by parent_id in line with it,
     * creating it if needed: the same users, this role's permissions as far as they
     * exist under sanctum, and the permissions that exist under sanctum only. Those
     * are $sanctumOnlyPermissionIds when given, else the ones the mirror already has.
     */
    public function syncSanctumMirror(?array $sanctumOnlyPermissionIds = null): void
    {
        if (! $this->mirrorsToSanctum()) {
            return;
        }

        $mirror = $this->sanctumMirror()
            ?? resolve_static(
                static::class,
                'create',
                [
                    [
                        'name' => $this->name,
                        'guard_name' => 'sanctum',
                        'parent_id' => $this->getKey(),
                    ],
                ]
            );

        $sanctumOnlyPermissionIds ??= resolve_static(Permission::class, 'query')
            ->whereKey($mirror->permissions()->pluck('permissions.id'))
            ->whereNotIn(
                'name',
                resolve_static(Permission::class, 'query')
                    ->where('guard_name', $this->guard_name)
                    ->select('name')
            )
            ->pluck('id')
            ->all();

        $mirror->syncPermissions(
            resolve_static(Permission::class, 'query')
                ->where('guard_name', 'sanctum')
                ->whereIn('name', $this->permissions()->pluck('permissions.name'))
                ->pluck('id')
                ->merge($sanctumOnlyPermissionIds)
                ->unique()
                ->all()
        );

        $mirror
            ->users()
            ->sync($this->users()->pluck('users.id'));
    }
}
