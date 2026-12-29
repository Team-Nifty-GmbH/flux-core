<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Models\DocumentTemplate;

class DocumentTemplateList extends BaseDataTable
{
    public array $enabledCols = [
        'name',
        'model_type',
        'is_signable',
        'is_active',
    ];

    protected string $model = DocumentTemplate::class;
}
