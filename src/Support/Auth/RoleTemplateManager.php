<?php

namespace FluxErp\Support\Auth;

/**
 * Role templates registered by packages: a name and the permission names a new role
 * starts with. A template only creates a role, it never updates one, so a role made
 * from it belongs to the customer from then on.
 */
class RoleTemplateManager
{
    protected array $templates = [];

    public function all(): array
    {
        return $this->templates;
    }

    public function get(string $key): ?array
    {
        return $this->templates[$key] ?? null;
    }

    /**
     * Permissions are names or patterns ending in * (action.transaction.*), a leading !
     * excludes ("!action.agent.*"). Names
     * that exist under the sanctum guard only (e.g. for API servers) end up on the
     * sanctum mirror, names that do not exist are skipped.
     */
    public function register(string $key, string $name, array $permissions, ?string $description = null): void
    {
        $this->templates[$key] = [
            'name' => $name,
            'description' => $description,
            'permissions' => array_values($permissions),
        ];
    }

    public function unregister(string $key): void
    {
        unset($this->templates[$key]);
    }
}
