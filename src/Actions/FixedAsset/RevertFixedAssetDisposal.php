<?php

namespace FluxErp\Actions\FixedAsset;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\FixedAsset;
use FluxErp\Models\FixedAssetDepreciation;
use FluxErp\Rulesets\FixedAsset\RevertFixedAssetDisposalRuleset;
use FluxErp\Traits\Action\ReversesFixedAssetBookings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class RevertFixedAssetDisposal extends FluxAction
{
    use ReversesFixedAssetBookings;

    public static function models(): array
    {
        return [FixedAsset::class];
    }

    protected function getRulesets(): string|array
    {
        return RevertFixedAssetDisposalRuleset::class;
    }

    public function performAction(): FixedAsset
    {
        $fixedAsset = resolve_static(FixedAsset::class, 'query')
            ->whereKey($this->getData('fixed_asset_id'))
            ->lockForUpdate()
            ->firstOrFail();

        $this->ensureDisposed($fixedAsset);

        if ($fixedAsset->disposalLedgerBooking) {
            $this->reverseLedgerBooking($fixedAsset->disposalLedgerBooking);
        }

        $fixedAsset->depreciations()
            ->whereHas(
                'ledgerBooking',
                fn (Builder $query): Builder => $query->whereColumn(
                    'ledger_bookings.booking_date',
                    '<',
                    'fixed_asset_depreciations.booking_date'
                )
            )
            ->with('ledgerBooking')
            ->get()
            ->each(
                fn (FixedAssetDepreciation $depreciation): bool => $this->reverseDepreciation($depreciation)
            );

        $fixedAsset->fill([
            'disposal_ledger_account_id' => null,
            'disposal_ledger_booking_id' => null,
            'disposed_at' => null,
            'reversed_until' => today(),
        ]);
        $fixedAsset->calculateBookValue()
            ->save();

        return $fixedAsset->refresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->ensureDisposed(
            resolve_static(FixedAsset::class, 'query')
                ->whereKey($this->getData('fixed_asset_id'))
                ->firstOrFail(['id', 'disposed_at'])
        );
    }

    protected function ensureDisposed(FixedAsset $fixedAsset): void
    {
        if (! $fixedAsset->disposed_at) {
            throw ValidationException::withMessages([
                'fixed_asset_id' => ['The fixed asset has not been disposed of.'],
            ])
                ->errorBag('revertFixedAssetDisposal');
        }
    }
}
