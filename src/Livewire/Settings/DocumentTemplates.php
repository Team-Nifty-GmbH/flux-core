<?php

namespace FluxErp\Livewire\Settings;

use FluxErp\Contracts\OffersPrinting;
use FluxErp\Facades\Editor;
use FluxErp\Livewire\DataTables\DocumentTemplateList;
use FluxErp\Livewire\Forms\DocumentTemplateForm;
use FluxErp\Support\Livewire\Attributes\DataTableForm;
use FluxErp\Traits\Livewire\DataTable\DataTableHasFormEdit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

class DocumentTemplates extends DocumentTemplateList
{
    use DataTableHasFormEdit {
        DataTableHasFormEdit::edit as baseEdit;
    }

    #[DataTableForm]
    public DocumentTemplateForm $documentTemplateForm;

    #[Locked]
    public string $editorId;

    protected ?string $includeBefore = 'flux::livewire.settings.document-templates';

    public function mount(): void
    {
        parent::mount();
        $this->editorId = 'editor-' . uniqid();
    }

    public function edit(string|int|null $id = null): void
    {
        $this->baseEdit($id);

        $this->updatedDocumentTemplateFormModelType();
    }

    public function getViewData(): array
    {
        return array_merge(
            parent::getViewData(),
            [
                'modelTypes' => $this->getModelTypes(),
            ]
        );
    }

    public function updatedDocumentTemplateFormModelType(): void
    {
        $this->skipRender();
        $variables = json_encode(
            Editor::getTranslatedVariables($this->documentTemplateForm->model_type)
        );

        $this->js(<<<JS
            const editorElement = document.querySelector('[x-ref="editor-{$this->editorId}"]');
            if (editorElement) {
                const alpineData = Alpine.\$data(editorElement.closest('[x-data*="setupEditor"]'));
                if (alpineData) {
                    alpineData.bladeVariables = $variables;
                }
            }
        JS);
    }

    protected function getModelTypes(): array
    {
        return collect(Relation::morphMap())
            ->filter(fn (string $modelClass) => is_a(
                resolve_static($modelClass, 'class'),
                OffersPrinting::class,
                true
            ))
            ->map(fn (string $modelClass, string $key) => [
                'value' => $key,
                'label' => __(Str::headline($key)),
            ])
            ->values()
            ->all();
    }
}
