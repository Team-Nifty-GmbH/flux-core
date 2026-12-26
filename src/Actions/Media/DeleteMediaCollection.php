<?php

namespace FluxErp\Actions\Media;

use FluxErp\Actions\FluxAction;
use FluxErp\Helpers\Helper;
use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use FluxErp\Rulesets\Media\DeleteMediaCollectionRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class DeleteMediaCollection extends FluxAction
{
    public static function models(): array
    {
        return [Media::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteMediaCollectionRuleset::class;
    }

    public function performAction(): ?bool
    {
        // Delete every media on its own, only the model events remove the files
        $deleted = resolve_static(Media::class, 'query')
            ->where('model_type', $this->getData('model_type'))
            ->where('model_id', $this->getData('model_id'))
            ->where(function (Builder $query): void {
                $query->where(
                    'collection_name',
                    'LIKE',
                    resolve_static(Helper::class, 'escapeLike', [$this->getData('collection_name')]) . '.%'
                )
                    ->orWhere('collection_name', $this->getData('collection_name'));
            })
            ->get()
            ->each(function (Media $media): void {
                $media->delete();
            })
            ->isNotEmpty();

        resolve_static(MediaFolder::class, 'query')
            ->join('media_folder_model AS mfm', 'media_folders.id', '=', 'mfm.media_folder_id')
            ->where('mfm.model_type', $this->getData('model_type'))
            ->where('mfm.model_id', $this->getData('model_id'))
            ->where(function (Builder $query): void {
                $query->where(
                    'media_folders.parent_collection',
                    'LIKE',
                    resolve_static(Helper::class, 'escapeLike', [$this->getData('collection_name')]) . '.%'
                )
                    ->orWhere('media_folders.parent_collection', $this->getData('collection_name'));
            })
            ->each(fn (MediaFolder $folder) => $folder->delete());

        return $deleted;
    }

    protected function validateData(): void
    {
        parent::validateData();

        if (morph_to($this->getData('model_type'), $this->getData('model_id'))
            ->hasReadOnlyMedia($this->getData('collection_name'))
        ) {
            throw ValidationException::withMessages([
                'collection_name' => ['The media collection is read-only and cannot be modified.'],
            ])
                ->errorBag('deleteMediaCollection');
        }
    }
}
