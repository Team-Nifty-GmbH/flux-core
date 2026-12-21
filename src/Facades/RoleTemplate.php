<?php

namespace FluxErp\Facades;

use FluxErp\Support\Auth\RoleTemplateManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static array all()
 * @method static array|null get(string $key)
 * @method static void register(string $key, string $name, array $permissions, ?string $description = null)
 * @method static void unregister(string $key)
 *
 * @see RoleTemplateManager
 */
class RoleTemplate extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return RoleTemplateManager::class;
    }
}
