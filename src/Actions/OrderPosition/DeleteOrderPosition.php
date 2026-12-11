<?php

namespace FluxErp\Actions\OrderPosition;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\OrderPosition;
use FluxErp\Rulesets\OrderPosition\DeleteOrderPositionRuleset;
use Illuminate\Validation\ValidationException;

class DeleteOrderPosition extends FluxAction
{
    public static function models(): array
    {
        return [OrderPosition::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteOrderPositionRuleset::class;
    }

    public function performAction(): ?bool
    {
        $orderPosition = resolve_static(OrderPosition::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        $deleted = $orderPosition->delete();

        if ($this->getData('recalculate_order', false)) {
            $orderPosition->order
                ->calculatePrices()
                ->save();
        }

        return $deleted;
    }

    protected function validateData(): void
    {
        parent::validateData();

        $errors = [];
        $orderPosition = resolve_static(OrderPosition::class, 'query')
            ->whereKey($this->data['id'])
            ->with('order:id,is_locked')
            ->first();

        if ($orderPosition->order->is_locked) {
            $errors += [
                'is_locked' => ['Order is locked'],
            ];
        }

        if ($orderPosition->is_bundle_position) {
            $errors += [
                'is_bundle_position' => ['You cannot delete a bundle position.'],
            ];
        }

        if (resolve_static(
            OrderPosition::class,
            'hasConfiguredParent',
            ['parentId' => $orderPosition->parent_id]
        )) {
            $errors += [
                'parent_id' => [
                    __('Configuration positions can only be changed through the configuration.'),
                ],
            ];
        }

        if ($orderPosition->descendants()->exists()) {
            $errors += [
                'has_descendants' => ['You cannot delete an order position that has descendants.'],
            ];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)->errorBag('deleteOrderPosition');
        }
    }
}
