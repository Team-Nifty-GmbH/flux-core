<?php

namespace FluxErp\Traits\Model;

use FluxErp\Helpers\Helper;
use FluxErp\Models\Media as FluxMedia;
use FluxErp\Models\MediaFolder;
use FluxErp\Models\Scopes\ExcludeDocumentsScope;
use FluxErp\Models\Scopes\FamilyTreeScope;
use FluxErp\Support\MediaLibrary\MediaCollection;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Normalizer;
use Spatie\Image\Enums\Fit;
use Spatie\Image\Exceptions\InvalidManipulation;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

trait InteractsWithMedia
{
    use \Spatie\MediaLibrary\InteractsWithMedia;

    public function mediaFolders(): MorphToMany
    {
        return $this->morphToMany(MediaFolder::class, 'model', 'media_folder_model');
    }

    public function addMediaCollection(string $name): MediaCollection
    {
        $mediaCollection = MediaCollection::create($name);

        $this->mediaCollections[$name] = $mediaCollection;

        return $mediaCollection;
    }

    /**
     * May the current user see the files of this record? By default everybody who may open its page.
     */
    public function allowsMediaAccess(): bool
    {
        $detailRoute = method_exists($this, 'getDetailRouteName') ? $this->getDetailRouteName() : null;

        return user_can_access_route(blank($detailRoute) ? 'media-grid' : $detailRoute);
    }

    public function deleteAllMedia(): self
    {
        $query = $this->media()->withoutGlobalScope(ExcludeDocumentsScope::class);

        if (
            (clone $query)
                ->where('retain_until', '>=', today()->toDateString())
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'media' => [__('Documents are kept until their retention period ends.')],
            ]);
        }

        $query->cursor()->each(fn (Media $media) => $media->delete());

        return $this;
    }

    public function getMediaAsTree(array $exclude = []): array
    {
        $mediaFolders = resolve_static(MediaFolder::class, 'familyTree')
            ->whereKey($this->mediaFolders()->pluck('id')->toArray())
            ->whereKeyNot($exclude)
            ->whereNull('parent_collection')
            ->get()
            ->flatten();

        $mediaCollections = collect(
            array_merge(
                $registeredMediaCollections = $this->getRegisteredMediaCollections()
                    ->map(fn ($mediaCollection) => [
                        'name' => __(Str::headline($mediaCollection->name)),
                        'slug' => $mediaCollection->name,
                        'is_static' => true,
                    ])
                    ->filter(fn (array $mediaCollection) => ! in_array($mediaCollection['slug'], $exclude, true))
                    ->toArray(),
                $this->media()
                    ->when($exclude, function (Builder $query) use ($exclude): void {
                        $query->where(function (Builder $query) use ($exclude): void {
                            foreach ($exclude as $collection) {
                                $query->where(
                                    'collection_name',
                                    'NOT LIKE',
                                    $collection . '%',
                                );
                            }
                        });
                    })
                    ->groupBy('collection_name')
                    ->pluck('collection_name')
                    ->filter(
                        fn ($collectionName) => ! in_array(
                            $collectionName,
                            data_get($registeredMediaCollections, '*.slug'),
                            true
                        )
                    )
                    ->map(fn ($media) => [
                        'name' => __(Str::of($media)->afterLast('.')->headline()->toString()),
                        'slug' => $media,
                    ])
                    ->toArray(),
                $mediaFolders->toArray()
            )
        )
            ->sortBy('slug')
            ->toArray();

        $undotted = [];
        foreach ($mediaCollections as $mediaCollection) {
            $slug = data_get($mediaCollection, 'slug') ?? '';

            if (! str_contains($slug, '.')) {
                Arr::set($undotted, $slug, $mediaCollection);

                continue;
            }

            $parts = explode('.', $slug);
            $lastIndex = count($parts) - 1;
            $cursor = &$undotted;
            $childSlug = '';

            foreach ($parts as $index => $part) {
                $childSlug = $childSlug === '' ? $part : $childSlug . '.' . $part;

                if ($index === $lastIndex && ! is_null(data_get($mediaCollection, 'id'))) {
                    $cursor[$part] = $mediaCollection;

                    break;
                }

                if (! array_key_exists($part, $cursor) || ! is_array($cursor[$part])) {
                    $cursor[$part] = [
                        'name' => __(Str::headline($part)),
                        'slug' => $childSlug,
                    ];
                }

                if (
                    ! array_key_exists('children', $cursor[$part])
                    || ! is_array($cursor[$part]['children'])
                ) {
                    $cursor[$part]['children'] = [];
                }

                $cursor = &$cursor[$part]['children'];
            }

            unset($cursor);
        }

        return $this->calculateTree($undotted);
    }

    public function getMediaDiskName(string $collectionName = 'default'): string
    {
        if ($collectionDisk = $this->getMediaCollection($collectionName)?->diskName) {
            return $collectionDisk;
        }

        $disk = config('media-library.disk_name');

        return $disk === 'public' && $this->storesMediaPrivately() ? 'local' : $disk;
    }

    public function getMediaModel(): string
    {
        return resolve_static(FluxMedia::class, 'class');
    }

    public function isDocumentOwnedBy(?Authenticatable $user): bool
    {
        return false;
    }

    public function hasReadOnlyMedia(string $collectionName): bool
    {
        // the database compares case and accent insensitive, so check the names it actually matches
        return $this->isReadOnlyMediaCollection($collectionName)
            || $this->media()
                ->where(function (Builder $query) use ($collectionName): void {
                    $query->where(
                        'collection_name',
                        'LIKE',
                        resolve_static(Helper::class, 'escapeLike', [$collectionName]) . '.%'
                    )
                        ->orWhere('collection_name', $collectionName);
                })
                ->distinct()
                ->pluck('collection_name')
                ->contains(fn (string $name): bool => $this->isReadOnlyMediaCollection($name))
            || $this->mediaFolders()
                ->where(function (Builder $query) use ($collectionName): void {
                    $query->where(
                        'parent_collection',
                        'LIKE',
                        resolve_static(Helper::class, 'escapeLike', [$collectionName]) . '.%'
                    )
                        ->orWhere('parent_collection', $collectionName);
                })
                ->get(['media_folders.id', 'media_folders.is_readonly'])
                ->contains(fn (MediaFolder $folder): bool => $folder->is_readonly
                    || $folder->getAllDescendantsQuery()->where('is_readonly', true)->exists()
                );
    }

    public function isReadOnlyMediaCollection(string $collectionName): bool
    {
        // compare the base collection the way the database does: ignoring case, accents and padding
        $normalize = fn (string $name): string => Str::of(Normalizer::normalize($name, Normalizer::FORM_KC) ?: $name)
            ->replaceMatches('/\p{C}/u', '')
            ->before('.')
            ->ascii()
            ->lower()
            ->trim()
            ->toString();

        return $this->getRegisteredMediaCollections()
            ->contains(fn (object $collection): bool => data_get($collection, 'readOnly') === true
                && $normalize($collection->name) === $normalize($collectionName)
            );
    }

    /**
     * @throws InvalidManipulation
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('preview')
            ->fit(Fit::Max, 150, 150)
            ->keepOriginalImageFormat()
            ->quality(80)
            ->optimize();

        $this->addMediaConversion('thumb')
            ->fit(Fit::Max, 100, 100)
            ->keepOriginalImageFormat()
            ->quality(80)
            ->optimize();

        $this->addMediaConversion('thumb_280x280')
            ->fit(Fit::Max, 280, 280)
            ->keepOriginalImageFormat()
            ->quality(80)
            ->optimize();

        $this->addMediaConversion('thumb_400x400')
            ->fit(Fit::Max, 400, 400)
            ->keepOriginalImageFormat()
            ->quality(80)
            ->optimize();

        $this->addMediaConversion('thumb_800x800')
            ->fit(Fit::Max, 800, 800)
            ->keepOriginalImageFormat()
            ->quality(80)
            ->optimize();
    }

    public function storesMediaPrivately(): bool
    {
        return false;
    }

    protected function calculateTree(array $mediaCollections): array
    {
        $node = [];
        foreach ($mediaCollections as $item) {
            $node[] = [
                'id' => ($id = data_get($item, 'id')) ?? Str::uuid()->toString(),
                'name' => data_get($item, 'name'),
                'slug' => $slug = data_get($item, 'slug'),
                'is_readonly' => data_get($item, 'is_readonly') ?? false,
                'is_static' => data_get($item, 'is_static') ?? false,
                'children' => array_merge(
                    $this->calculateTree(
                        array_merge(
                            data_get($item, 'children') ?? [],
                            is_null($id) ?
                                $this->mediaFolders()
                                    ->where('parent_collection', $slug)
                                    ->withGlobalScope(
                                        resolve_static(FamilyTreeScope::class, 'class'),
                                        app(FamilyTreeScope::class)
                                    )
                                    ->get()
                                    ->toArray()
                                : []
                        )
                    ),
                    resolve_static(FluxMedia::class, 'query')
                        ->when(
                            $id,
                            fn (Builder $query) => $query
                                ->where('model_type', morph_alias(MediaFolder::class))
                                ->where('model_id', $id),
                            fn (Builder $query) => $query
                                ->where('model_type', $this->getMorphClass())
                                ->where('model_id', $this->getKey())
                                ->where('collection_name', $slug)
                        )
                        ->orderBy('name', 'ASC')
                        ->get([
                            'id',
                            'uuid',
                            'model_type',
                            'model_id',
                            'collection_name',
                            'name',
                            'file_name',
                            'mime_type',
                            'disk',
                            'conversions_disk',
                            'size',
                            'manipulations',
                            'custom_properties',
                            'generated_conversions',
                            'responsive_images',
                            'created_at',
                        ])
                        ->makeVisible(['name', 'collection_name'])
                        ->toArray()
                ),
            ];
        }

        return collect($node)
            ->sortBy('name')
            ->values()
            ->toArray();
    }
}
