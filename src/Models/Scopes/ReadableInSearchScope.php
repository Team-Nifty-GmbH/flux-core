<?php

namespace FluxErp\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Limits a model to its readable() records while a search request is answered,
 * no matter if it is searched itself or reached through a relation.
 */
class ReadableInSearchScope implements Scope
{
    public const REQUEST_ATTRIBUTE = 'searchReadableOnly';

    public function apply(Builder $builder, Model $model): void
    {
        if (request()->attributes->get(static::REQUEST_ATTRIBUTE)) {
            $builder->readable();
        }
    }
}
