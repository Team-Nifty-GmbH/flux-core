<?php

namespace FluxErp\Actions\DocumentTemplate;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\DocumentTemplate;
use FluxErp\Models\OrderType;
use FluxErp\Rulesets\DocumentTemplate\DeleteDocumentTemplateRuleset;
use Illuminate\Database\Eloquent\Builder;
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

        $printViewName = resolve_static(DocumentTemplate::class, 'query')
            ->whereKey($this->getData('id'))
            ->first()
            ->printViewName();

        if (resolve_static(OrderType::class, 'query')
            ->where(fn (Builder $query) => $query->whereJsonContains('print_layouts', $printViewName)
                ->orWhereJsonContains('post_stock_print_layouts', $printViewName)
                ->orWhereJsonContains('reserve_stock_print_layouts', $printViewName)
            )
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'id' => [__('The document template is used as print layout of an order type.')],
            ])->errorBag('deleteDocumentTemplate');
        }
    }
}
