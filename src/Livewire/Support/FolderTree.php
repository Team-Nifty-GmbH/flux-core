<?php

namespace FluxErp\Livewire\Support;

use Exception;
use FluxErp\Actions\BlockedFile\BlockFile;
use FluxErp\Actions\Media\DeleteMedia;
use FluxErp\Actions\Media\DeleteMediaCollection;
use FluxErp\Actions\Media\UpdateMedia;
use FluxErp\Actions\MediaFolder\DeleteMediaFolder;
use FluxErp\Actions\MediaFolder\UpdateMediaFolder;
use FluxErp\Helpers\Helper;
use FluxErp\Livewire\Forms\MediaFolderForm;
use FluxErp\Models\Media;
use FluxErp\Models\Media as MediaModel;
use FluxErp\Models\MediaFolder;
use FluxErp\Models\Pivots\MediaFolderModel;
use FluxErp\Traits\Livewire\Actions;
use FluxErp\Traits\Livewire\BindsModelRecord;
use FluxErp\Traits\Livewire\LoadsMediaTree;
use FluxErp\Traits\Livewire\WithFilePond;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Modelable;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Spatie\Permission\Exceptions\UnauthorizedException;

abstract class FolderTree extends Component
{
    use Actions, BindsModelRecord, LoadsMediaTree, WithFilePond;

    public $files = [];

    public MediaFolderForm $folder;

    #[Locked]
    public array $mediaTree = [];

    #[Modelable]
    public ?int $modelId = null;

    #[Locked]
    public bool $isReadonly = false;

    /** @var class-string<Model> */
    protected string $modelType;

    public function render(): View|Factory|Application
    {
        return view('flux::livewire.folder-tree');
    }

    public function blockFile(int $mediaId): bool
    {
        if (! $this->findMedia($mediaId)) {
            return false;
        }

        try {
            BlockFile::make(['media_id' => $mediaId])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (Exception $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        return true;
    }

    public function delete(MediaModel $media): bool
    {
        if (! $this->findMedia($media->getKey())) {
            return false;
        }

        try {
            DeleteMedia::make($media->toArray())
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (Exception $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        return true;
    }

    public function deleteCollection(int|string $id, string|array|null $collection = null): bool
    {
        if (is_int($id)) {
            try {
                DeleteMediaFolder::make([
                    'id' => $id,
                    'model_type' => morph_alias($this->modelType),
                    'model_id' => $this->modelId,
                ])
                    ->checkPermission()
                    ->validate()
                    ->execute();
            } catch (UnauthorizedException|ValidationException $e) {
                exception_to_notifications($e, $this, form: $this->folder);

                return false;
            }

            return true;
        }

        if (! $collection) {
            return false;
        }

        $collection = is_array($collection) ? implode('.', $collection) : $collection;

        try {
            DeleteMediaCollection::make([
                'model_type' => morph_alias($this->modelType),
                'model_id' => $this->modelId,
                'collection_name' => $collection,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (UnauthorizedException|ValidationException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        return true;
    }

    public function getRules(): array
    {
        return [
            'files.*' => 'required|' . (config('livewire.temporary_file_upload.rules') ?? 'file|max:12288'),
        ];
    }

    public function getTree(array $exclude = []): array
    {
        if (! $this->modelType || ! $this->modelId) {
            return [];
        }

        return resolve_static($this->modelType, 'query')
            ->whereKey($this->modelId)
            ->first()
            ?->getMediaAsTree($exclude) ?? [];
    }

    #[Renderless]
    public function hasSingleFile(int|string|null $id, string $collectionName): bool
    {
        if (is_null($id)) {
            return false;
        }

        // get the base collection name - ignore subfolders
        $baseCollection = str_contains($collectionName, '.') ?
            explode('.', $collectionName)[0] : $collectionName;

        return (is_int($id) && resolve_static(MediaFolder::class, 'query')
            ->whereKey($id)
            ->where('max_files', 1)
            ->exists())
            ?: (
                data_get(
                    resolve_static($this->modelType, 'query')
                        ->whereKey($this->modelId)
                        ->first()
                        ?->getMediaCollection($baseCollection),
                    'singleFile',
                )
                ?? false
            );
    }

    #[Renderless]
    public function moveItem(
        array $subject,
        array $target,
        ?string $subjectPath,
        ?string $targetPath
    ): bool {
        $subjectPath = $this->resolveSubjectPath($subject, $subjectPath);
        $targetPath = $this->resolveTargetPath($target, $targetPath);

        if (! $subjectPath || ! $targetPath) {
            return false;
        }

        $subjectType = $this->determineNodeType($subject);
        $targetType = $this->determineNodeType($target);

        if (! $this->canMove($subjectType, $targetType, $subject, $target, $subjectPath, $targetPath)) {
            $this->toast()
                ->error(__('Move failed'), __('This operation is not allowed.'))
                ->send();

            return false;
        }

        return match (true) {
            $subjectType === 'folder' => $this->moveFolder($subject, $target),
            $subjectType === 'collection' => $this->moveCollection($subject, $subjectPath, $targetPath),
            default => $this->moveMedia($subject, $target, $targetPath, $targetType),
        };
    }

    #[Renderless]
    public function readOnly(int|string|null $id, string $collectionName): bool
    {
        // collection ids are uuid strings, only integer ids are folders
        return (
            is_int($id)
            && resolve_static(MediaFolder::class, 'query')
                ->whereKey($id)
                ->first(['id', 'parent_id', 'is_readonly'])
                ?->isReadOnly()
        )
            || (
                resolve_static($this->modelType, 'query')
                    ->whereKey($this->modelId)
                    ->first(['id'])
                    ?->isReadOnlyMediaCollection($collectionName) ?? false
            );
    }

    #[Renderless]
    public function saveFolder(array $attributes): false|array
    {
        $isNew = data_get($attributes, 'is_new', false);
        $parentId = data_get($attributes, 'parent_id');
        $hasStringParent = is_string($parentId);
        $hasStringId = is_string(data_get($attributes, 'id'));

        // Handle virtual folder updates (renaming collections)
        if ($hasStringId && ! $isNew) {
            $path = data_get($attributes, 'path') ?? '';
            $attributes['slug'] = $this->collectionSegment($attributes, $path);
            $replace = Str::replaceLast(Str::afterLast($path, '.'), $attributes['slug'], $path);

            if (
                $path !== $replace
                && (
                    $this->collectionIsReadOnly($path)
                    || $this->collectionIsReadOnly($replace)
                )
            ) {
                $this->toast()
                    ->error(__('Error'), __('This operation is not allowed.'))
                    ->send();

                return false;
            }

            if ($path !== $replace) {
                resolve_static(Media::class, 'query')
                    ->where('model_type', morph_alias($this->modelType))
                    ->where('model_id', $this->modelId)
                    ->where(function (Builder $query) use ($path): void {
                        $query->where(
                            'collection_name',
                            'LIKE',
                            resolve_static(Helper::class, 'escapeLike', [$path]) . '.%'
                        )
                            ->orWhere('collection_name', $path);
                    })
                    ->update([
                        'collection_name' => $this->replacePrefix($replace, $path),
                    ]);

                resolve_static(MediaFolder::class, 'query')
                    ->join('media_folder_model AS mfm', 'media_folders.id', '=', 'mfm.media_folder_id')
                    ->where('mfm.model_type', morph_alias($this->modelType))
                    ->where('mfm.model_id', $this->modelId)
                    ->where(function (Builder $query) use ($path): void {
                        $query->where(
                            'media_folders.parent_collection',
                            'LIKE',
                            resolve_static(Helper::class, 'escapeLike', [$path]) . '.%'
                        )
                            ->orWhere('media_folders.parent_collection', $path);
                    })
                    ->each(fn (MediaFolder $folder) => $folder->update([
                        'parent_collection' => $replace . mb_substr($folder->parent_collection, mb_strlen($path)),
                    ]));
            }

            return $attributes;
        }

        // a collection is not a record, the folder is positioned by its path instead
        if ($hasStringParent) {
            $attributes['parent_id'] = null;
        }

        unset($attributes['is_new'], $attributes['path']);
        if ($hasStringId) {
            unset($attributes['id']);
        }

        try {
            $this->folder->reset();
            $this->folder->fill($attributes);

            $this->folder->model_type = morph_alias($this->modelType);
            $this->folder->model_id = $this->modelId;
            $this->folder->save();
        } catch (UnauthorizedException|ValidationException $e) {
            exception_to_notifications($e, $this, form: $this->folder);

            return false;
        }

        $folder = array_merge(
            ['children' => data_get($attributes, 'children') ?? []],
            array_intersect_key(
                $this->folder->getActionResult()->toArray(),
                array_flip([
                    'id',
                    'parent_id',
                    'parent_collection',
                    'name',
                    'slug',
                    'is_readonly',
                    'is_static',
                    'children',
                ])
            )
        );

        if ($hasStringParent) {
            $folder['parent_id'] = $parentId;
        }

        return $folder;
    }

    #[Renderless]
    public function saveMedia(array $media): false|array
    {
        $mediaId = (int) data_get($media, 'id');

        if ($this->isReadonly || ! $this->findMedia($mediaId)) {
            return false;
        }

        try {
            $updated = UpdateMedia::make([
                'id' => $mediaId,
                'name' => data_get($media, 'name'),
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (UnauthorizedException|ValidationException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        return array_merge($media, $updated->only(['name']));
    }

    protected function canMove(
        string $subjectType,
        string $targetType,
        array $subject,
        array $target,
        string $subjectPath,
        string $targetPath
    ): bool {
        return ! $this->isReadonly
            && $targetType !== 'media'
            && ! ($subjectType === 'folder' && $targetType !== 'folder')
            && ($subjectType === 'media' || ! $this->readOnly(data_get($subject, 'id'), $subjectPath))
            && ($subjectType !== 'collection' || ! $this->collectionIsReadOnly($subjectPath))
            && ! $this->readOnly(data_get($target, 'id'), $targetPath);
    }

    protected function collectionIsReadOnly(string $path): bool
    {
        return resolve_static($this->modelType, 'query')
            ->whereKey($this->modelId)
            ->first(['id'])
            ?->hasReadOnlyMedia($path) ?? true;
    }

    protected function collectionSegment(array $subject, string $path): string
    {
        $name = data_get($subject, 'name') ?? '';
        $segment = Str::afterLast($path, '.');

        // The tree shows collection names translated, an unchanged name keeps its segment
        if ($segment !== '' && $name === __(Str::headline($segment))) {
            return $segment;
        }

        return Str::of($name)
            ->lower()
            ->replace('.', '')
            ->replace('_', ' ')
            ->snake()
            ->toString();
    }

    protected function determineNodeType(array $node): string
    {
        return match (true) {
            ! is_null(data_get($node, 'file_name')) => 'media',
            is_int(data_get($node, 'id')) => 'folder',
            default => 'collection',
        };
    }

    protected function findMedia(int $mediaId): ?MediaModel
    {
        $media = resolve_static(MediaModel::class, 'query')
            ->whereKey($mediaId)
            ->first();

        return match (true) {
            $media?->model_type === morph_alias($this->modelType)
                && (int) $media->model_id === (int) $this->modelId,
            $media?->model_type === morph_alias(MediaFolder::class)
                && $this->isTreeFolder($media->model) => $media,
            default => null,
        };
    }

    protected function isTreeFolder(?MediaFolder $folder): bool
    {
        return $folder
            && resolve_static(MediaFolderModel::class, 'query')
                ->whereIntegerInRaw('media_folder_id', array_merge([$folder->getKey()], $folder->ancestorKeys()))
                ->where('model_type', morph_alias($this->modelType))
                ->where('model_id', $this->modelId)
                ->exists();
    }

    protected function moveCollection(array $subject, string $subjectPath, string $targetPath): bool
    {
        $newCollectionName = $targetPath . '.' . $this->collectionSegment($subject, $subjectPath);

        if ($newCollectionName !== $subjectPath) {
            resolve_static(Media::class, 'query')
                ->where('model_type', morph_alias($this->modelType))
                ->where('model_id', $this->modelId)
                ->where(function (Builder $query) use ($subjectPath): void {
                    $query->where(
                        'collection_name',
                        'LIKE',
                        resolve_static(Helper::class, 'escapeLike', [$subjectPath]) . '.%'
                    )
                        ->orWhere('collection_name', $subjectPath);
                })
                ->update([
                    'collection_name' => $this->replacePrefix($newCollectionName, $subjectPath),
                ]);

            resolve_static(MediaFolder::class, 'query')
                ->join('media_folder_model AS mfm', 'media_folders.id', '=', 'mfm.media_folder_id')
                ->where('mfm.model_type', morph_alias($this->modelType))
                ->where('mfm.model_id', $this->modelId)
                ->where('media_folders.parent_collection', $subjectPath)
                ->update([
                    'parent_collection' => $newCollectionName,
                ]);
        }

        $this->toast()
            ->success(__('Moved successfully'))
            ->send();

        return true;
    }

    protected function moveFolder(array $subject, array $target): bool
    {
        try {
            UpdateMediaFolder::make([
                'id' => data_get($subject, 'id'),
                'parent_id' => is_int($parentId = data_get($target, 'id')) ? $parentId : null,
                'parent_collection' => data_get($target, 'slug'),
                'model_type' => morph_alias($this->modelType),
                'model_id' => $this->modelId,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (UnauthorizedException|ValidationException $e) {
            exception_to_notifications($e, $this, form: $this->folder);

            return false;
        }

        $this->toast()
            ->success(__('Moved successfully'))
            ->send();

        return true;
    }

    protected function moveMedia(
        array $subject,
        array $target,
        string $targetPath,
        string $targetType
    ): bool {
        $targetModel = $targetType === 'collection'
            ? resolve_static($this->modelType, 'query')->whereKey($this->modelId)->first()
            : resolve_static(MediaFolder::class, 'query')->whereKey(data_get($target, 'id'))->first();

        $media = $this->findMedia(data_get($subject, 'id'));

        if (
            ! $media
            || ! $targetModel
            || (
                $targetType === 'folder'
                && ! $this->isTreeFolder($targetModel)
            )
        ) {
            $this->toast()
                ->error(__('Move failed'), __('Media not found.'))
                ->send();

            return false;
        }

        if ($media->isReadOnly()) {
            $this->toast()
                ->error(__('Move failed'), __('This operation is not allowed.'))
                ->send();

            return false;
        }

        $isAlreadyInTarget = $targetType === 'folder'
            ? $media->model_type === morph_alias(MediaFolder::class)
                && (int) $media->model_id === (int) data_get($target, 'id')
            : $media->model_type === morph_alias($this->modelType)
                && (int) $media->model_id === (int) $this->modelId
                && $media->collection_name === $targetPath;

        if (! $isAlreadyInTarget) {
            $media->move($targetModel, $targetPath);
        }

        $this->toast()
            ->success(__('Moved successfully'))
            ->send();

        return true;
    }

    protected function replacePrefix(string $replace, string $path): QueryBuilder
    {
        return DB::query()->selectRaw(
            'CONCAT(?, SUBSTRING(collection_name, ?))',
            [$replace, mb_strlen($path) + 1]
        );
    }

    protected function resolveSubjectPath(array $subject, ?string $subjectPath): ?string
    {
        $path = $subjectPath ?? data_get($subject, 'collection_name');

        if (is_null($path)) {
            $this->toast()
                ->error(__('Move failed'), __('Could not determine source path.'))
                ->send();
        }

        return $path;
    }

    protected function resolveTargetPath(array $target, ?string $targetPath): ?string
    {
        $path = $targetPath ?? data_get($target, 'slug') ?? data_get($target, 'collection_name');

        if (is_null($path)) {
            $this->toast()
                ->error(__('Move failed'), __('Could not determine target path.'))
                ->send();
        }

        return $path;
    }
}
