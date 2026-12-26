<?php

namespace FluxErp\Actions\DocumentTemplate;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\DocumentTemplate;
use FluxErp\Rulesets\DocumentTemplate\DeleteDocumentTemplateRuleset;
use Illuminate\Validation\ValidationException;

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

    protected function validateData(): void
    {
        parent::validateData();

        if (resolve_static(DocumentTemplate::class, 'query')
            ->whereKey($this->getData('id'))
            ->first()
            ->isOrderTypePrintLayout()
        ) {
            throw ValidationException::withMessages([
                'id' => [__('The document template is used as print layout of an order type.')],
            ])->errorBag('deleteDocumentTemplate');
        }
    }
}
