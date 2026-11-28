<?php

namespace FluxErp\Actions\DocumentTemplate;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\DocumentTemplate;
use FluxErp\Rulesets\DocumentTemplate\DeleteDocumentTemplateRuleset;

class DeleteDocumentTemplate extends FluxAction
{
    public static function models(): array
    {
        return [DocumentTemplate::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteDocumentTemplateRuleset::class;
    }

    public function performAction(): bool
    {
        return resolve_static(DocumentTemplate::class, 'query')
            ->whereKey($this->getData('id'))
            ->first()
            ->delete();
    }
}
