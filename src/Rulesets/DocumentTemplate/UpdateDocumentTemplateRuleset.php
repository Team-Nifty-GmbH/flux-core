<?php

namespace FluxErp\Rulesets\DocumentTemplate;

use FluxErp\Models\DocumentTemplate;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class UpdateDocumentTemplateRuleset extends FluxRuleset
{
    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => DocumentTemplate::class]),
            ],
            'name' => 'sometimes|required|string|max:255',
            'html_body' => 'nullable|string',
            'is_signable' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
