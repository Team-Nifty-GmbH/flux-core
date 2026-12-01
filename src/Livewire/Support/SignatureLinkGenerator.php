<?php

namespace FluxErp\Livewire\Support;

use FluxErp\Contracts\OffersPrinting;
use FluxErp\Contracts\SignablePrintView;
use FluxErp\Events\DocumentSignedEvent;
use FluxErp\Models\Media;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Modelable;
use Livewire\Component;
use Spatie\Permission\Exceptions\UnauthorizedException;

abstract class SignatureLinkGenerator extends Component
{
    public array $generatedUrls = [];

    public array $labels = [];

    #[Modelable]
    public int $modelId;

    public array $signedViews = [];

    public array $unsignedViews = [];

    protected string $modelType;

    public function mount(): void
    {
        $model = $this->getModel();
        $signable = array_keys(
            array_filter(
                $model->resolvePrintViews(),
                fn ($printView) => is_a($printView, SignablePrintView::class, true)
            )
        );

        $this->signedViews = resolve_static(Media::class, 'query')
            ->where('model_id', $this->modelId)
            ->where('model_type', morph_alias($this->modelType))
            ->where('collection_name', 'signature')
            ->get()
            ->map(fn ($media) => Str::after($media->name, 'signature-'))
            ->toArray();
        $this->unsignedViews = array_values(array_diff($signable, $this->signedViews));
        $this->labels = collect(array_merge($this->signedViews, $this->unsignedViews))
            ->mapWithKeys(fn (string $printView) => [
                $printView => $model->getPrintViewLabel($printView),
            ])
            ->all();
    }

    public function render(): View
    {
        return view('flux::livewire.support.signature-link-generator');
    }

    public function setPublicLink(string $printView): void
    {
        try {
            auth()->user()?->subscribeNotificationChannel(
                $this->getModel()->broadcastChannel(),
                resolve_static(DocumentSignedEvent::class, 'class')
            );
        } catch (UnauthorizedException|ValidationException $exception) {
            Log::warning(
                'Could not subscribe to the signature of a document.',
                ['exception' => $exception]
            );
        }

        $this->generatedUrls[$printView] = URL::signedRoute(
            'signature.public',
            [
                'uuid' => $this->getModel()->uuid,
                'model' => morph_alias($this->modelType),
                'print-view' => $printView,
            ]
        );
    }

    protected function getModel(): OffersPrinting
    {
        return resolve_static($this->modelType, 'query')->whereKey($this->modelId)->firstOrFail();
    }
}
