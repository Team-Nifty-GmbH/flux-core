<?php

namespace FluxErp\Actions\DocumentTemplate;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\DocumentTemplate;
use FluxErp\Rulesets\DocumentTemplate\UpdateDocumentTemplateRuleset;
use Illuminate\Validation\ValidationException;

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

        return $documentTemplate->withoutRelations()
            ->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        if (! is_null($this->getData('is_active'))
            && ! $this->getData('is_active')
            && resolve_static(DocumentTemplate::class, 'query')
                ->whereKey($this->getData('id'))
                ->first()
                ->isOrderTypePrintLayout()
        ) {
            throw ValidationException::withMessages([
                'is_active' => [__('The document template is used as print layout of an order type.')],
            ])->errorBag('updateDocumentTemplate');
        }
    }
}
