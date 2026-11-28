<?php

namespace FluxErp\Listeners;

use FluxErp\Events\DocumentSignedEvent;
use FluxErp\View\Printing\DocumentTemplate\DocumentTemplateView;
use Illuminate\Support\Str;

class StoreSignedDocumentSubscriber
{
    public function handle(DocumentSignedEvent $event): void
    {
        $model = $event->signature->model;
        $printViewName = Str::after($event->signature->name, 'signature-');
        $viewClass = data_get($model?->resolvePrintViews() ?? [], $printViewName);

        if (! is_string($viewClass) || ! is_a($viewClass, DocumentTemplateView::class, true)) {
            return;
        }

        $viewClass::make($model)
            ->setPrintViewName($printViewName)
            ->embedSignature()
            ->print()
            ->attachToModel();
    }

    public function subscribe(): array
    {
        return [
            resolve_static(DocumentSignedEvent::class, 'class') => 'handle',
        ];
    }
}
