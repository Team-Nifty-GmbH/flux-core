<?php

namespace FluxErp\Traits\Model;

use FluxErp\Models\Scopes\ReadableInSearchScope;

/**
 * The search returns only the records that the scopeReadable() of the model allows.
 */
trait ReadableInSearch
{
    public static function bootReadableInSearch(): void
    {
        static::addGlobalScope(app(ReadableInSearchScope::class));
    }
}
