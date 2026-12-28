<?php

namespace FluxErp\Actions\Media;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use FluxErp\Rulesets\Media\DownloadMultipleMediaRuleset;
use FluxErp\Support\MediaLibrary\FluxMediaStream;
use FluxErp\Support\MediaLibrary\MediaAccess;
use Illuminate\Support\Str;
use Spatie\Permission\Exceptions\UnauthorizedException;

class DownloadMultipleMedia extends FluxAction
{
    public static function models(): array
    {
        return [Media::class, MediaFolder::class];
    }

    protected static function getReturnResult(): bool
    {
        return parent::getReturnResult() ?? true;
    }

    protected function getRulesets(): string|array
    {
        return DownloadMultipleMediaRuleset::class;
    }

    public function performAction(): FluxMediaStream
    {
        return FluxMediaStream::create(Str::finish($this->getData('file_name'), '.zip'))
            ->when(
                $mediaFolders = $this->getData('media_folders'),
                fn (FluxMediaStream $stream) => $stream->addMediaFolder(
                    resolve_static(
                        MediaFolder::class,
                        $this->getData('with_subfolders') ? 'familyTree' : 'query'
                    )
                        ->whereKey($mediaFolders)
                        ->get()
                ),
                fn (FluxMediaStream $stream) => $stream->addMedia(
                    resolve_static(Media::class, 'query')
                        ->whereKey($this->getData('media'))
                        ->get()
                )
            );
    }

    protected function prepareForValidation(): void
    {
        $this->data['file_name'] ??= 'media';
        $this->data['with_subfolders'] ??= true;
    }

    protected function validateData(): void
    {
        parent::validateData();

        if ($this->getData('with_subfolders')
            && count($mediaFolders = $this->getData('media_folders')) > 1
        ) {
            foreach ($mediaFolders as $id) {
                $ancestors = resolve_static(MediaFolder::class, 'query')
                    ->whereKey($id)
                    ->first()
                    ?->ancestorKeys() ?? [];

                // Remove all but the uppermost folder of the duplicates
                $duplicates = array_intersect(array_merge([$id], $ancestors), $mediaFolders);
                array_pop($duplicates);

                $mediaFolders = array_diff($mediaFolders, $duplicates);
            }

            $this->data['media_folders'] = array_values($mediaFolders);
        }

        if (resolve_static(MediaAccess::class, 'appliesToUser') && ! $this->allowsMedia()) {
            throw UnauthorizedException::forPermissions(['action.' . static::name()]);
        }
    }

    protected function allowsMedia(): bool
    {
        if (! resolve_static(MediaAccess::class, 'allowsKeys', ['keys' => $this->getData('media') ?? []])) {
            return false;
        }

        if (! $folderIds = $this->getData('media_folders')) {
            return true;
        }

        if ($this->getData('with_subfolders')) {
            // a subfolder follows the folders above it, unless it hangs on a record of its own
            $folderIds = resolve_static(MediaFolder::class, 'query')
                ->whereKey($folderIds)
                ->get()
                ->flatMap(fn (MediaFolder $folder): array => $folder->getAllDescendantsQuery()
                    ->whereHas('mediaFolderModel')
                    ->pluck('id')
                    ->all()
                )
                ->merge($folderIds)
                ->unique()
                ->all();
        }

        return array_all(
            $folderIds,
            fn (int|string $id): bool => resolve_static(
                MediaAccess::class,
                'allowsRecord',
                ['modelType' => morph_alias(MediaFolder::class), 'modelId' => $id]
            )
        );
    }
}
