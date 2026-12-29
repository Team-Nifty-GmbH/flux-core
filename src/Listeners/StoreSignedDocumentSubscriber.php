<?php

namespace FluxErp\Listeners;

use FluxErp\Events\DocumentSignedEvent;
use FluxErp\View\Printing\DocumentTemplate\DocumentTemplateView;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class StoreSignedDocumentSubscriber
{
    public function handle(DocumentSignedEvent $event): void
    {
        $model = $event->signature->model;
        $printViewName = Str::after($event->signature->name, 'signature-');
        $viewClass = data_get(
            $model?->ignorePrintPermissions()
                ->resolvePrintViews() ?? [],
            $printViewName
        );

        if (
            ! is_string($viewClass)
            || ! is_a($viewClass, DocumentTemplateView::class, true)
        ) {
            return;
        }

        try {
            $viewClass::make($model)
                ->setPrintViewName($printViewName)
                ->embedSignature()
                ->print()
                ->attachToModel();
        } catch (Throwable $exception) {
            Log::warning('Could not file the signed document.', ['exception' => $exception]);
        }
    }

    public function subscribe(): array
    {
        return [
            resolve_static(DocumentSignedEvent::class, 'class') => 'handle',
        ];
    }
}
