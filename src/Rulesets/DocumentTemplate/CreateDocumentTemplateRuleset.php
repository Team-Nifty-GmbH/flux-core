<?php

namespace FluxErp\Rulesets\DocumentTemplate;

use FluxErp\Contracts\OffersPrinting;
use FluxErp\Rules\MorphClassExists;
use FluxErp\Rulesets\FluxRuleset;

class CreateDocumentTemplateRuleset extends FluxRuleset
{
    public function rules(): array
    {
        return [
            'model_type' => [
                'required',
                'string',
                app(MorphClassExists::class, ['implements' => OffersPrinting::class]),
            ],
            'name' => 'required|string|max:255',
            'html_body' => 'nullable|string',
            'is_signable' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
