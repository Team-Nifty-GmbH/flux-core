<?php

namespace FluxErp\Support\MediaLibrary;

use FluxErp\Models\Media;
use FluxErp\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Collection;

/**
 * Whoever sees a record sees its files. A model decides on its own files in allowsMediaAccess(),
 * an application with its own rules binds a subclass in the container.
 */
class MediaAccess
{
    public static function allows(Media $media): bool
    {
        return static::allowsRecord($media->model_type, $media->model_id);
    }

    public static function allowsRecord(?string $modelType, int|string|null $modelId): bool
    {
        if (! static::appliesToUser()) {
            return false;
        }

        $class = blank($modelType) ? null : (morphed_model($modelType) ?? $modelType);

        if (is_null($class) || blank($modelId) || ! is_a($class, Model::class, true)) {
            return static::allowsWithoutRecord();
        }

        $record = resolve_static($class, 'query')
            ->whereKey($modelId)
            ->first();

        if (is_null($record)) {
            return static::allowsWithoutRecord()
                && static::isMissing($class, $modelId);
        }

        return method_exists($record, 'allowsMediaAccess')
            ? $record->allowsMediaAccess()
            : user_can_access_route('media-grid');
    }

    /**
     * For actions that take file ids. Unknown ids are left to the validation of the action.
     */
    public static function allowsKeys(array $keys): bool
    {
        if (! static::appliesToUser()) {
            return true;
        }

        $media = resolve_static(Media::class, 'query')
            ->whereKey($keys)
            ->get(['id', 'model_type', 'model_id', 'collection_name']);

        return static::filter($media)->count() === $media->count();
    }

    /**
     * Portal logins and tokens are limited by their own scopes and permissions.
     */
    public static function appliesToUser(): bool
    {
        return is_a(auth()->user(), resolve_static(User::class, 'class'));
    }

    /**
     * Asks once per record and collection, no matter how many files are given.
     */
    public static function filter(Collection $media): Collection
    {
        return $media
            ->groupBy(fn (Media $item): string => implode(':', [
                $item->model_type,
                $item->model_id,
                $item->collection_name,
            ]))
            ->filter(fn (Collection $items): bool => static::allows($items->first()))
            ->flatten(1);
    }

    protected static function allowsWithoutRecord(): bool
    {
        return auth()->user()->hasRole('Super Admin');
    }

    /**
     * Deleted counts as missing, hidden by another scope (e.g. the tenant) does not.
     */
    protected static function isMissing(string $class, int|string $modelId): bool
    {
        $query = resolve_static($class, 'query');

        if (
            in_array(SoftDeletes::class, class_uses_recursive($query->getModel()))
            && $query->clone()
                ->withoutGlobalScope(SoftDeletingScope::class)
                ->whereKey($modelId)
                ->exists()
        ) {
            return true;
        }

        return $query->withoutGlobalScopes()
            ->whereKey($modelId)
            ->doesntExist();
    }
}
