<?php

namespace FluxErp\Livewire\Features;

use FluxErp\Contracts\SignablePrintView;
use FluxErp\Events\DocumentSignedEvent;
use FluxErp\Livewire\Forms\MediaUploadForm;
use FluxErp\Models\Media;
use FluxErp\Traits\Livewire\Actions;
use FluxErp\Traits\Livewire\WithFileUploads;
use FluxErp\View\Printing\PrintableView;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Ramsey\Uuid\Uuid;
use Spatie\Permission\Exceptions\UnauthorizedException;

class SignaturePublicLink extends Component
{
    use Actions, WithFileUploads;

    #[Locked, Url]
    public ?string $model = null;

    #[Locked, Url(as: 'print-view')]
    public ?string $printView = null;

    public MediaUploadForm $signature;

    public $signatureUpload = null;

    #[Locked]
    public ?string $uuid;

    public function mount(): void
    {
        if (! $this->uuid || ! $this->printView || ! $this->model) {
            abort(404);
        }

        $this->getPrintViewName();

        $this->signature->fill(
            resolve_static(Media::class, 'query')
                ->where('model_id', $this->getModel()->id)
                ->where('model_type', $this->model)
                ->where('collection_name', 'signature')
                ->where('name', 'signature-' . $this->printView)
                ->firstOr(fn () => [])
        );
        $this->signature->custom_properties['name'] ??= auth()->user()?->name;
    }

    public function render(): string
    {
        config([
            'livewire.layout' => 'flux::layouts.printing',
            'livewire.component_layout' => 'flux::layouts.printing',
        ]);
        // This ensures livewire recognizes the content and wraps the view around it
        // override the x-layouts.print with an empty div
        $layout = PrintableView::getLayout();
        PrintableView::setLayout(null);

        try {
            return Blade::render(
                '<div>{!! $view !!} @include(\'flux::livewire.features.signature-public-link\')</div>',
                [
                    'view' => $this->getModel()
                        ->print()
                        ->renderView($this->getPrintViewName()),
                    'modelInstance' => morphed_model($this->model)::query()
                        ->where('uuid', $this->uuid)
                        ->firstOrFail(),
                ]
            );
        } finally {
            PrintableView::setLayout($layout);
        }
    }

    public function save(): bool
    {
        // add to which type it belongs
        if ($this->signature->stagedFiles || $this->signature->id) {
            Validator::make(
                ['name' => data_get($this->signature->custom_properties, 'name')],
                ['name' => 'required|string|max:255']
            )->validate();

            $this->signature->fill([
                'name' => 'signature-' . $this->printView,
                'model_type' => $this->model,
                'model_id' => $this->getModel()->getKey(),
                'collection_name' => 'signature',
                'disk' => 'local',
                'stagedFiles' => [
                    array_merge(
                        $this->signature->stagedFiles[0],
                        [
                            'name' => 'signature-' . $this->printView,
                            'file_name' => data_get(
                                $this->signature->stagedFiles[0],
                                'temporary_filename',
                                Uuid::uuid4()->toString()
                            ) . '.png',
                        ]
                    ),
                ],
            ]);

            try {
                $this->signature
                    ->setCheckPermission(false)
                    ->force()
                    ->save();

                event(DocumentSignedEvent::make($this->signature->getActionResult()));
            } catch (ValidationException|UnauthorizedException $e) {
                exception_to_notifications($e, $this, form: $this->signature);
                $this->skipRender();

                return false;
            }
        }

        activity()
            ->performedOn($this->getModel())
            ->event('signature_added')
            ->log(__(
                ':view signature has been added by :name',
                [
                    'view' => $this->printView,
                    'name' => auth()->user()?->name
                        ?? data_get($this->signature->custom_properties, 'name'),
                ]
            ));

        return true;
    }

    protected function getModel(): Model
    {
        return Cache::store('array')->rememberForever(
            'flux-erp.signature-public-link.' . $this->uuid,
            fn () => morphed_model($this->model)::query()
                ->where('uuid', $this->uuid)
                ->firstOrFail()
                ->ignorePrintPermissions()
        );
    }

    protected function getPrintViewName(): string
    {
        abort_unless(
            is_a(
                data_get($this->getModel()->resolvePrintViews(), $this->printView) ?? '',
                SignablePrintView::class,
                true
            ),
            404
        );

        return $this->printView;
    }
}
