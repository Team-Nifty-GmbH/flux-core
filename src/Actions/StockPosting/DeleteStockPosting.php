<?php

namespace FluxErp\Actions\StockPosting;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\StockPosting;
use FluxErp\Rulesets\StockPosting\DeleteStockPostingRuleset;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class DeleteStockPosting extends FluxAction
{
    public static function models(): array
    {
        return [StockPosting::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteStockPostingRuleset::class;
    }

    public function performAction(): ?bool
    {
        $stockPosting = resolve_static(StockPosting::class, 'query')
            ->whereKey($this->data['id'])
            ->first();

        // The same lock a new posting takes, so nothing can build on this one between the check and the delete
        return Cache::lock('stock-posting-' . $stockPosting->warehouse_id . '-' . $stockPosting->product_id, 10)
            ->block(5, function () use ($stockPosting): ?bool {
                $this->ensureUntouched($stockPosting->refresh());

                return $stockPosting->delete();
            });
    }

    protected function ensureUntouched(StockPosting $stockPosting): void
    {
        // Every later posting carries the running stock on, and a removal already took stock from its layers.
        // A receipt with a parent is one half of a transfer, deleting it alone would lose the stock.
        $isUntouched = is_null($stockPosting->parent_id)
            && bccomp($stockPosting->posting, 0, 10) === 1
            && bccomp($stockPosting->remaining_stock ?? 0, $stockPosting->posting, 10) === 0
            && bccomp($stockPosting->reserved_stock ?? 0, 0, 10) === 0
            && resolve_static(StockPosting::class, 'query')
                ->where('warehouse_id', $stockPosting->warehouse_id)
                ->where('product_id', $stockPosting->product_id)
                ->where('id', '>', $stockPosting->getKey())
                ->doesntExist();

        if (! $isUntouched) {
            throw ValidationException::withMessages([
                'id' => ['The stock posting is already in use, correct it with a counter posting.'],
            ])
                ->errorBag('deleteStockPosting');
        }
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->ensureUntouched(
            resolve_static(StockPosting::class, 'query')
                ->whereKey($this->getData('id'))
                ->first()
        );
    }
}
