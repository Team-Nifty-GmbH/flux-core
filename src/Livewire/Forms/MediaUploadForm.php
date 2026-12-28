<?php

namespace FluxErp\Livewire\Forms;

use Error;
use FluxErp\Actions\FluxAction;
use FluxErp\Actions\Media\ReplaceMedia;
use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Models\Media as MediaModel;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Spatie\MediaLibrary\MediaCollections\Models\Collections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class MediaUploadForm extends MediaForm
{
    public array $stagedFiles = [];

    #[Locked]
    public array|TemporaryUploadedFile|null $uploadedFile = null;

    protected array|TemporaryUploadedFile|Media|null $file = null;

    protected bool $force = false;

    public function __get(string $name): mixed
    {
        if ($name !== 'file') {
            throw new Error('Cannot access protected property ' . static::class . '::$' . $name);
        }

        return $this->file;
    }

    public function __set(string $name, $value): void
    {
        $this->{$name} = $value;

        if ($name === 'file') {
            $this->generatePreviewUrls();
            $this->uploadedFile = $value;
        }
    }

    public function fill($values): void
    {
        parent::fill($values);

        if ($values instanceof Media) {
            $this->file = $values;

            $this->generatePreviewUrls();
        } elseif ($values instanceof MediaCollection) {
            $this->file = [];
            foreach ($values as $value) {
                $this->file[] = $value;
            }

            $this->generatePreviewUrls();
        }
    }

    public function force(): static
    {
        $this->force = true;

        return $this;
    }

    public function generatePreviewUrls(): void
    {
        if (is_array($this->file)) {
            foreach ($this->file as $file) {
                $this->stagedFiles[] = $this->arrayFromUpload($file);
            }
        } else {
            $this->stagedFiles = [$this->arrayFromUpload($this->file)];
        }
    }

    public function replace(): void
    {
        $response = $this->makeAction('replace')
            ->validate()
            ->when($this->checkPermission, fn (FluxAction $action) => $action->checkPermission())
            ->execute();

        $this->fill($response);
    }

    public function save(): void
    {
        $stagedFiles = collect($this->stagedFiles)->sortBy(fn ($file) => $file['shouldDelete'] ?? false);
        $owner = $this->only(['model_type', 'model_id', 'collection_name']);

        foreach ($stagedFiles as $file) {
            $this->fill($owner);

            $id = filter_var(data_get($file, 'id'), FILTER_VALIDATE_INT) ?: null;
            $shouldDelete = (bool) data_get($file, 'shouldDelete');

            if ($shouldDelete
                && (! $id || resolve_static(MediaModel::class, 'query')->whereKey($id)->doesntExist())
            ) {
                continue;
            }

            $upload = $shouldDelete ? null : $this->stagedUpload(data_get($file, 'upload'));

            if (($id && ! $this->ownsMedia($id)) || (! $id && ! $upload)) {
                throw ValidationException::withMessages([
                    'stagedFiles' => ['Your file upload failed. Please try again.'],
                ]);
            }

            $this->fill(array_merge(
                Arr::only($file, ['name', 'file_name']),
                [
                    'id' => $id,
                    'shouldDelete' => $shouldDelete,
                    'media' => $upload?->getRealPath(),
                    'media_type' => null,
                ]
            ));

            if ($this->id && $upload) {
                $this->replace();
            } elseif ($this->id) {
                parent::save();
            } else {
                $this->create();
            }
        }
    }

    public function stagedUpload(mixed $signedFilename): ?TemporaryUploadedFile
    {
        $filename = is_string($signedFilename)
            ? TemporaryUploadedFile::extractPathFromSignedPath($signedFilename)
            : false;

        if ($filename === false) {
            return null;
        }

        $upload = TemporaryUploadedFile::createFromLivewire($filename);

        return $upload->exists() ? $upload : null;
    }

    protected function arrayFromUpload(TemporaryUploadedFile|Media $file): array
    {
        if ($file instanceof Media) {
            return [
                'id' => $file->getKey(),
                'name' => $file->name,
                'file_name' => $file->file_name,
                'mime_type' => $file->mime_type,
                'preview_url' => $file->getFullUrl(),
                'lightbox_url' => $file->getFullUrl(),
            ];
        }

        return [
            'name' => $file->getClientOriginalName(),
            'temporary_filename' => $file->getFilename(),
            'upload' => TemporaryUploadedFile::signPath($file->getFilename()),
            'file_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'preview_url' => $file->isPreviewable() ? $file->temporaryUrl() : route('icons', ['name' => 'document']),
            'lightbox_url' => $file->isPreviewable() ? $file->temporaryUrl() : null,
        ];
    }

    protected function getActions(): array
    {
        return array_merge(
            parent::getActions(),
            [
                'create' => UploadMedia::class,
                'replace' => ReplaceMedia::class,
            ]
        );
    }

    protected function makeAction(string $name, ?array $data = null): FluxAction
    {
        return parent::makeAction($name, $data)->force($this->force);
    }

    protected function ownsMedia(int $id): bool
    {
        return resolve_static(MediaModel::class, 'query')
            ->whereKey($id)
            ->where('model_type', $this->model_type)
            ->where('model_id', $this->model_id)
            ->where('collection_name', $this->collection_name)
            ->exists();
    }
}
