<?php

namespace FluxErp\Models;

use FluxErp\Models\Pivots\MediaFolderModel;
use FluxErp\Support\MediaLibrary\MediaAccess;
use FluxErp\Traits\Model\CascadeSoftDeletes;
use FluxErp\Traits\Model\HasParentChildRelations;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;

class MediaFolder extends FluxModel implements HasMedia
{
    use CascadeSoftDeletes, HasParentChildRelations, HasUserModification, HasUuid, InteractsWithMedia;

    protected array $cascadeDeletes = [
        'children',
    ];

    protected static function booted(): void
    {
        static::saving(function (MediaFolder $model): void {
            if ($model->parent_id) {
                $model->parent_collection = null;
            }
        });

        static::creating(function (MediaFolder $model): void {
            $model->slug ??= Str::of($model->name)
                ->replace('.', '_')
                ->snake()
                ->toString();
        });

        static::created(function (MediaFolder $model): void {
            $model->slug = $model->buildSlug();

            $model->saveQuietly();
        });

        static::updating(function (MediaFolder $model): void {
            if ($model->isDirty(['parent_id', 'parent_collection', 'name'])) {
                $model->slug = $model->buildSlug();
            }
        });

        static::saved(function (MediaFolder $model): void {
            if ($model->wasChanged(['parent_id', 'slug'])) {
                $original = $model->getRawOriginal('slug');
                $quotedSlug = $model->getConnection()->getPdo()->quote($model->slug);

                if ($quotedSlug === false) {
                    $quotedSlug = '\'' . addslashes($model->slug) . '\'';
                }

                $model->getAllDescendantsQuery()
                    ->update([
                        'slug' => DB::raw('CONCAT(' . $quotedSlug
                            . ', SUBSTRING(slug, ' . (mb_strlen($original) + 1) . '))'
                        ),
                    ]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'mime_types' => 'array',
            'is_readonly' => 'boolean',
        ];
    }

    public function mediaFolderModel(): HasOne
    {
        return $this->hasOne(MediaFolderModel::class, 'media_folder_id');
    }

    // Public methods

    /**
     * A folder follows the records it or a folder above it hangs on, without one it is listed on the media page only.
     */
    public function allowsMediaAccess(): bool
    {
        $links = resolve_static(MediaFolderModel::class, 'query')
            ->whereIntegerInRaw('media_folder_id', [$this->getKey(), ...$this->ancestorKeys()])
            ->get(['model_type', 'model_id']);

        return $links->isEmpty()
            ? user_can_access_route('media-grid')
            : $links->contains(fn (MediaFolderModel $link): bool => resolve_static(
                MediaAccess::class,
                'allowsRecord',
                ['modelType' => $link->model_type, 'modelId' => $link->model_id]
            ));
    }

    public function isReadOnly(): bool
    {
        return $this->is_readonly
            || $this->getAllAncestorsQuery()
                ->where('is_readonly', true)
                ->exists();
    }

    public function buildSlug(): string
    {
        return implode('.',
            array_filter([
                $this->parent?->slug ?? $this->parent_collection,
                Str::of($this->name)
                    ->replace('.', '_')
                    ->snake()
                    ->append('|' . $this->getKey())
                    ->toString(),
            ])
        );
    }

    public function moveMediaToPrivateDisk(): void
    {
        $mediaIds = resolve_static(Media::class, 'query')
            ->withoutGlobalScopes()
            ->where('model_type', $this->getMorphClass())
            ->whereIntegerInRaw('model_id', array_merge([$this->getKey()], $this->descendantKeys()))
            ->pluck('id')
            ->all();

        if ($mediaIds) {
            Artisan::queue('flux:move-media-to-private-disk', ['--media' => $mediaIds, '--max-seconds' => 45])
                ->afterCommit();
        }
    }

    public function storesMediaPrivately(): bool
    {
        return resolve_static(MediaFolderModel::class, 'query')
            ->whereIntegerInRaw('media_folder_id', array_merge([$this->getKey()], $this->ancestorKeys()))
            ->distinct()
            ->pluck('model_type')
            ->contains(function (string $modelType): bool {
                $model = morphed_model($modelType);

                return $model
                    && method_exists($model, 'storesMediaPrivately')
                    && app($model)->storesMediaPrivately();
            });
    }
}
