<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Actions\Media\DeleteMedia;
use FluxErp\Livewire\Forms\MediaForm;
use FluxErp\Models\Media;
use FluxErp\Support\MediaLibrary\MediaAccess;
use FluxErp\Traits\Livewire\SupportsFileDownloads;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Renderless;
use Spatie\Permission\Exceptions\UnauthorizedException;
use TeamNiftyGmbH\DataTable\Htmlables\DataTableButton;

class MediaList extends BaseDataTable
{
    use SupportsFileDownloads;

    public array $enabledCols = [
        'file_name',
        'collection_name',
    ];

    public array $formatters = [
        'url' => 'image',
    ];

    public ?string $includeBefore = 'flux::livewire.datatables.media-list';

    public MediaForm $mediaForm;

    protected array $readableRecords = [];

    protected string $model = Media::class;

    protected function getRowActions(): array
    {
        return [
            DataTableButton::make()
                ->icon('arrow-down-tray')
                ->text(__('Download'))
                ->attributes([
                    'x-on:click' => 'show = false; $wire.download(record.id)',
                ]),
            DataTableButton::make()
                ->icon('pencil')
                ->text(__('Edit'))
                ->wireClick('edit(record.id); show = false;'),
            DataTableButton::make()
                ->icon('eye')
                ->text(__('View'))
                ->href('record.original_url')
                ->attributes([
                    'target' => '_blank',
                    'x-bind:href' => 'record.original_url',
                ]),
            DataTableButton::make()
                ->icon('trash')
                ->color('red')
                ->text(__('Delete'))
                ->when(fn () => resolve_static(DeleteMedia::class, 'canPerformAction', [false]))
                ->attributes([
                    'wire:flux-confirm.type.error' => __('wire:confirm.delete', ['model' => __('Media')]),
                    'wire:click' => 'deleteMedia(record.id).then(() => show = false)',
                ]),
        ];
    }

    #[Renderless]
    public function edit(Media $media): void
    {
        abort_unless(resolve_static(MediaAccess::class, 'allows', ['media' => $media]), 403);

        $media->makeVisible([
            'id',
            'name',
            'file_name',
            'collection_name',
            'disk',
            'size',
            'mime_type',
            'created_at',
        ]);
        $this->mediaForm->fill($media);

        $this->js(<<<'JS'
            $tsui.open.modal('edit-media');
        JS);
    }

    public function save(): bool
    {
        try {
            $this->mediaForm->save();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->mediaForm);

            return false;
        }

        $this->loadData();

        return true;
    }

    protected function getBuilder(Builder $builder): Builder
    {
        return $builder->addSelect('model_type', 'disk', 'conversions_disk', 'generated_conversions', 'mime_type');
    }

    protected function getLeftAppends(): array
    {
        return [
            'name' => [
                'url',
            ],
        ];
    }

    protected function augmentItemArray(array &$itemArray, Model $item): void
    {
        /** @var Media $item */
        $itemArray['collection_name'] = $item->collection_name;

        if (! $this->isReadable($item)) {
            $itemArray['url'] = route('icons', ['name' => 'document']);
            $itemArray['original_url'] = null;

            return;
        }

        $itemArray['url'] = $item->hasGeneratedConversion('thumb')
            ? $item->getUrl('thumb')
            : (
                Str::startsWith((string) $item->mime_type, 'image/')
                    ? $item->getUrl()
                    : route('icons', ['name' => 'document'])
            );
        $itemArray['original_url'] = $item->original_url;
    }

    protected function isReadable(Media $media): bool
    {
        $key = implode(':', [$media->model_type, $media->model_id, $media->collection_name]);

        return $this->readableRecords[$key] ??= resolve_static(
            MediaAccess::class,
            'allows',
            ['media' => $media]
        );
    }
}
