<?php

namespace FluxErp\Actions\DocumentTemplate;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\DocumentTemplate;
use FluxErp\Rulesets\DocumentTemplate\UpdateDocumentTemplateRuleset;

class UpdateDocumentTemplate extends FluxAction
{
    protected array $dontTrim = [
        'html_body',
    ];

    public static function models(): array
    {
        return [DocumentTemplate::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateDocumentTemplateRuleset::class;
    }

    public function performAction(): DocumentTemplate
    {
        $documentTemplate = resolve_static(DocumentTemplate::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();
        $documentTemplate->fill($this->getData());
        $documentTemplate->save();

        return $documentTemplate->withoutRelations()->fresh();
    }
}
