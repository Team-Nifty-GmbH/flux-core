<?php

namespace FluxErp\Traits\Model;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Cache;

trait HasDefault
{
    protected static string $defaultColumn = 'is_default';

    private bool $updatedDefault = false;

    public static function default(): ?static
    {
        $cacheKey = 'default_' . morph_alias(static::class);

        $attributes = Cache::memo()
            ->rememberForever(
                $cacheKey,
                fn () => resolve_static(static::class, 'query')
                    ->where(static::$defaultColumn, true)
                    ->first()
                    ?->getAttributes()
            );

        if (! is_null($attributes) && ! is_array($attributes)) {
            Cache::memo()->forget($cacheKey);
            $attributes = resolve_static(static::class, 'query')
                ->where(static::$defaultColumn, true)
                ->first()
                ?->getAttributes();
        }

        if (! $attributes) {
            return null;
        }

        $model = app(static::class)->forceFill($attributes)->syncOriginal();
        $model->exists = true;

        return $model;
    }

    protected static function bootHasDefault(): void
    {
        static::saving(
            function (Model $model): void {
                if ($model->isDirty(static::$defaultColumn) && $model->{static::$defaultColumn}) {
                    $model->setUpdatedDefault();
                }

                // if a default column is given at least one model has to be default
                if (
                    ! $model->{static::$defaultColumn}
                    && static::query()->where(static::$defaultColumn, true)->doesntExist()
                ) {
                    $model->{static::$defaultColumn} = true;
                }
            }
        );

        static::saved(function (Model $model): void {
            if ($model->getUpdatedDefault()) {
                static::query()
                    ->withoutGlobalScope(SoftDeletingScope::class)
                    ->whereKeyNot($model->getKey())
                    ->where(static::$defaultColumn, true)
                    ->update([static::$defaultColumn => false]);

                $model->setUpdatedDefault(false);
            }

            static::forgetCachedDefault($model);
        });

        static::deleted(function (Model $model): void {
            static::forgetCachedDefault($model);

            if ($model->{static::$defaultColumn}) {
                $default = static::query()->first();
                if ($default) {
                    $default->{static::$defaultColumn} = true;
                    $default->save();
                }
            }
        });
    }

    protected static function forgetCachedDefault(Model $model): void
    {
        $forget = fn (): bool => Cache::memo()->forget('default_' . morph_alias(static::class));

        $forget();
        $model->getConnection()->afterCommit($forget);
        $model->getConnection()->afterRollBack($forget);
    }

    public function getUpdatedDefault(): bool
    {
        return $this->updatedDefault;
    }

    public function setUpdatedDefault(bool $updated = true): void
    {
        $this->updatedDefault = $updated;
    }
}
