<?php

namespace FluxErp\Actions\Discount;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Discount;
use FluxErp\Rulesets\Discount\CreateDiscountRuleset;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class CreateDiscount extends FluxAction
{
    public static function models(): array
    {
        return [Discount::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateDiscountRuleset::class;
    }

    public function performAction(): Discount
    {
        $orderColumn = Arr::pull($this->data, 'order_column');

        $discount = app(Discount::class, ['attributes' => $this->getData()]);
        $discount->save();

        if ($orderColumn) {
            $discount->order_column = $orderColumn;
            $discount->save();
        }

        return $discount->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        // Check discount is max 1 if is_percentage = true
        if ($this->getData('is_percentage')
            && $this->getData('discount') > 1
        ) {
            throw ValidationException::withMessages([
                'discount' => [__('validation.max', ['attribute' => 'discount', 'max' => 1])],
            ])
                ->errorBag('createDiscount');
        }

        if (app(Discount::class, ['attributes' => $this->getData()])->belongsToLockedOrder()) {
            throw ValidationException::withMessages([
                'is_locked' => ['Order is locked'],
            ])
                ->errorBag('createDiscount');
        }
    }
}
