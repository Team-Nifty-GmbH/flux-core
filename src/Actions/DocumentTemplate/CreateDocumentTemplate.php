<?php

namespace FluxErp\Actions\DocumentTemplate;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\DocumentTemplate;
use FluxErp\Rulesets\DocumentTemplate\CreateDocumentTemplateRuleset;

class CreateDocumentTemplate extends FluxAction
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
        return CreateDocumentTemplateRuleset::class;
    }

    public function performAction(): DocumentTemplate
    {
        /** @var DocumentTemplate $documentTemplate */
        $documentTemplate = app(DocumentTemplate::class, ['attributes' => $this->getData()]);
        $documentTemplate->save();

        return $documentTemplate->refresh();
    }
}
