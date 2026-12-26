<?php

namespace FluxErp\Livewire\Forms;

use FluxErp\Actions\DocumentTemplate\CreateDocumentTemplate;
use FluxErp\Actions\DocumentTemplate\DeleteDocumentTemplate;
use FluxErp\Actions\DocumentTemplate\UpdateDocumentTemplate;
use FluxErp\Traits\Livewire\Form\SupportsAutoRender;
use Livewire\Attributes\Locked;

class DocumentTemplateForm extends FluxForm
{
    use SupportsAutoRender;

    public ?string $html_body = null;

    #[Locked]
    public ?int $id = null;

    public bool $is_active = true;

    public bool $is_signable = false;

    public ?string $model_type = null;

    public ?string $name = null;

    protected function getActions(): array
    {
        return [
            'create' => CreateDocumentTemplate::class,
            'update' => UpdateDocumentTemplate::class,
            'delete' => DeleteDocumentTemplate::class,
        ];
    }
}
