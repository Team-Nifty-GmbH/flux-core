<?php

namespace FluxErp\Rulesets\DocumentTemplate;

use FluxErp\Models\DocumentTemplate;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class DeleteDocumentTemplateRuleset extends FluxRuleset
{
    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => DocumentTemplate::class]),
            ],
        ];
    }
}
