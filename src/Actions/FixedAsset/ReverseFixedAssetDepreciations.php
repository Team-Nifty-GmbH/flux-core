<?php

namespace FluxErp\Actions\FixedAsset;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\FixedAsset;
use FluxErp\Models\FixedAssetDepreciation;
use FluxErp\Rulesets\FixedAsset\ReverseFixedAssetDepreciationsRuleset;
use FluxErp\Traits\Action\ReversesFixedAssetBookings;
use Illuminate\Validation\ValidationException;

class ReverseFixedAssetDepreciations extends FluxAction
{
    use ReversesFixedAssetBookings;

    public static function models(): array
    {
        return [FixedAsset::class];
    }

    protected function getRulesets(): string|array
    {
        return ReverseFixedAssetDepreciationsRuleset::class;
    }

    public function performAction(): int
    {
        $fixedAsset = resolve_static(FixedAsset::class, 'query')
            ->whereKey($this->getData('fixed_asset_id'))
            ->lockForUpdate()
            ->firstOrFail();

        $this->ensureNotDisposed($fixedAsset);

        $depreciations = $fixedAsset->depreciations()
            ->booked()
            ->whereDate('booking_date', '>=', $this->getData('from'))
            ->with('ledgerBooking')
            ->orderBy('sequence')
            ->get();

        $depreciations->each(
            fn (FixedAssetDepreciation $depreciation): bool => $this->reverseDepreciation($depreciation)
        );

        $fixedAsset->reversed_until = max(
            $fixedAsset->reversed_until,
            $depreciations->last()?->booking_date
        );
        $fixedAsset->calculateBookValue()
            ->save();

        return $depreciations->count();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->ensureNotDisposed(
            resolve_static(FixedAsset::class, 'query')
                ->whereKey($this->getData('fixed_asset_id'))
                ->firstOrFail(['id', 'disposed_at'])
        );
    }

    protected function ensureNotDisposed(FixedAsset $fixedAsset): void
    {
        if ($fixedAsset->disposed_at) {
            throw ValidationException::withMessages([
                'fixed_asset_id' => ['Revert the disposal before reversing depreciations.'],
            ])
                ->errorBag('reverseFixedAssetDepreciations');
        }
    }
}
