<?php

namespace FluxErp\Actions\Discount;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Discount;
use FluxErp\Rulesets\Discount\DeleteDiscountRuleset;
use Illuminate\Validation\ValidationException;

class DeleteDiscount extends FluxAction
{
    public static function models(): array
    {
        return [Discount::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteDiscountRuleset::class;
    }

    public function performAction(): ?bool
    {
        return resolve_static(Discount::class, 'query')
            ->whereKey($this->getData('id'))
            ->first()
            ->delete();
    }

    protected function validateData(): void
    {
        parent::validateData();

        if (resolve_static(Discount::class, 'query')
            ->whereKey($this->getData('id'))
            ->first(['id', 'model_type', 'model_id'])
            ->belongsToLockedOrder()
        ) {
            throw ValidationException::withMessages([
                'is_locked' => ['Order is locked'],
            ])
                ->errorBag('deleteDiscount');
        }
    }
}
