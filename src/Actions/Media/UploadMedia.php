<?php

namespace FluxErp\Actions\Media;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use FluxErp\Rules\MediaSource;
use FluxErp\Rulesets\Media\UploadMediaRuleset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileIsTooBig;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileUnacceptableForCollection;
use SplFileInfo;

class UploadMedia extends FluxAction
{
    protected bool $allowUrl = false;

    protected bool $force = false;

    public static function models(): array
    {
        return [Media::class];
    }

    protected function getRulesets(): string|array
    {
        return UploadMediaRuleset::class;
    }

    public function allowUrl(bool $allowUrl = true): static
    {
        $this->allowUrl = $allowUrl;

        return $this;
    }

    public function force($force = true): static
    {
        $this->force = $force;

        return $this;
    }

    public function performAction(): Model
    {
        $modelInstance = morphed_model($this->getData('model_type'))::query()
            ->whereKey($this->getData('model_id'))
            ->first();

        $diskName = $this->getData('disk') ?? (
            $modelInstance->getRegisteredMediaCollections()
                ->where('name', $this->getData('collection_name'))
                ->first()
                ?->diskName ?: config('media-library.disk_name')
        );
        $file = $this->getData('media');

        if ($this->getData('media_type') ?? false) {
            $fileAdder = $modelInstance->{'addMediaFrom' . $this->getData('media_type')}($file);
        } else {
            $fileAdder = $modelInstance->addMedia($file instanceof SplFileInfo ? $file->getRealPath() : $file);
        }

        try {
            $media = $fileAdder
                ->setName($this->getData('name'))
                ->usingFileName($this->getData('file_name'))
                ->withCustomProperties($this->getData('custom_properties') ?? [])
                ->withProperties(
                    Arr::except(
                        $this->getData(),
                        [
                            'model_type',
                            'model_id',
                            'media',
                            'media_type',
                            'categories',
                            'name',
                            'file_name',
                            'disk',
                            'conversion_disk',
                            'collection_name',
                            'mime_type',
                            'size',
                            'order_column',
                            'custom_properties',
                            'responsive_images',
                            'manipulations',
                        ]
                    )
                )
                ->preservingOriginal()
                ->storingConversionsOnDisk(config('flux.media.conversion'))
                ->toMediaCollection(collectionName: $this->getData('collection_name'), diskName: $diskName);
        } catch (FileIsTooBig) {
            throw ValidationException::withMessages([
                'media' => [
                    __('The file :name exceeds the maximum upload size of :max.', [
                        'name' => $this->getData('file_name'),
                        'max' => Number::fileSize((int) config('media-library.max_file_size')),
                    ]),
                ],
            ])
                ->errorBag('uploadMedia');
        } catch (FileUnacceptableForCollection $e) {
            throw ValidationException::withMessages([
                'media' => [$e->getMessage()],
            ])
                ->errorBag('uploadMedia');
        } finally {
            if (
                strtolower($this->getData('media_type') ?? '') === 'stream'
                && is_resource($this->getData('media'))
            ) {
                fclose($this->getData('media'));
            }
        }

        return $media->withoutRelations();
    }

    protected function prepareForValidation(): void
    {
        $this->data['file_name'] ??= match (true) {
            data_get($this->data, 'media') instanceof UploadedFile => $this->data['media']->getClientOriginalName(),
            data_get($this->data, 'media') instanceof SplFileInfo,
            resolve_static(
                MediaSource::class,
                'isStagedPath',
                ['path' => data_get($this->data, 'media')]
            ) => basename((string) $this->data['media']),
            default => hash('sha512', microtime() . Str::uuid()),
        };
        $this->data['name'] ??= $this->data['file_name'];
        $this->data['collection_name'] ??= 'default';
    }

    protected function validateData(): void
    {
        parent::validateData();

        // fetching a url makes the server send a request, so only code that asks for it may do so
        if (strtolower($this->getData('media_type') ?? '') === 'url' && ! $this->allowUrl) {
            throw ValidationException::withMessages([
                'media_type' => ['Media can not be loaded from a url here.'],
            ]);
        }

        if ($this->force) {
            return;
        }

        $model = morph_to($this->getData('model_type'), $this->getData('model_id'));

        // check if the media collection is read-only
        if (method_exists($model, 'isReadOnlyMediaCollection')
            && $model->isReadOnlyMediaCollection($this->getData('collection_name'))
        ) {
            throw ValidationException::withMessages([
                'collection_name' => [__('The media collection is read-only and cannot be modified.')],
            ])
                ->errorBag('uploadMedia');
        }

        if ($model instanceof MediaFolder && $model->isReadOnly()) {
            throw ValidationException::withMessages([
                'model_id' => [__('Folder is read-only')],
            ])
                ->errorBag('uploadMedia');
        }
    }
}
