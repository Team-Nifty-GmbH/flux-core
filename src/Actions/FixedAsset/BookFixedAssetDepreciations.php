<?php

namespace FluxErp\Actions\FixedAsset;

use FluxErp\Actions\FluxAction;
use FluxErp\Actions\LedgerBooking\CreateLedgerBooking;
use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Models\FixedAsset;
use FluxErp\Rulesets\FixedAsset\BookFixedAssetDepreciationsRuleset;
use FluxErp\Traits\Action\ValidatesFixedAsset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BookFixedAssetDepreciations extends FluxAction
{
    use ValidatesFixedAsset;

    public static function models(): array
    {
        return [FixedAsset::class];
    }

    protected function getRulesets(): string|array
    {
        return BookFixedAssetDepreciationsRuleset::class;
    }

    public function performAction(): int
    {
        $fixedAssets = resolve_static(FixedAsset::class, 'query')
            ->when(
                $this->getData('fixed_asset_id'),
                fn (Builder $query): Builder => $query->whereKey($this->getData('fixed_asset_id'))
            )
            ->whereHas('tenant')
            ->whereHas('depreciations', fn (Builder $query): Builder => $this->due($query))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return $fixedAssets->sum(
            fn (FixedAsset $fixedAsset): int => $this->bookFixedAsset($fixedAsset)
        );
    }

    protected function prepareForValidation(): void
    {
        $this->data['until'] ??= now()->toDateString();
    }

    protected function bookFixedAsset(FixedAsset $fixedAsset): int
    {
        if (! $this->hasUsableAccounts($fixedAsset)) {
            if ($this->getData('fixed_asset_id')) {
                throw ValidationException::withMessages([
                    'fixed_asset_id' => [
                        __('The ledger accounts of fixed asset :name can no longer be booked on.', [
                            'name' => $fixedAsset->name,
                        ]),
                    ],
                ])
                    ->errorBag('bookFixedAssetDepreciations');
            }

            Log::warning('Skipped the depreciations of a fixed asset, its ledger accounts can not be booked on.', [
                'fixed_asset_id' => $fixedAsset->getKey(),
                'ledger_account_id' => $fixedAsset->ledger_account_id,
                'depreciation_ledger_account_id' => $fixedAsset->depreciation_ledger_account_id,
            ]);

            return 0;
        }

        $depreciations = $this->due($fixedAsset->depreciations()->getQuery())
            ->orderBy('sequence')
            ->lockForUpdate()
            ->get(['id', 'fixed_asset_id', 'booking_date', 'amount']);

        foreach ($depreciations as $depreciation) {
            $ledgerBooking = CreateLedgerBooking::make([
                'tenant_id' => $fixedAsset->tenant_id,
                'credit_ledger_account_id' => $fixedAsset->ledger_account_id,
                'debit_ledger_account_id' => $fixedAsset->depreciation_ledger_account_id,
                'source_type' => $fixedAsset->getMorphClass(),
                'source_id' => $fixedAsset->getKey(),
                'amount' => $depreciation->getRawOriginal('amount'),
                'booking_date' => $fixedAsset
                    ->determineBookingDate(
                        $fixedAsset->disposed_at?->lt($depreciation->booking_date)
                            ? $fixedAsset->disposed_at
                            : $depreciation->booking_date
                    )
                    ->toDateString(),
                'booking_text' => Str::limit(
                    trim($fixedAsset->number . ' ' . $fixedAsset->name),
                    255,
                    ''
                ),
            ])
                ->validate()
                ->execute();

            $depreciation->ledgerBooking()
                ->associate($ledgerBooking)
                ->save();
        }

        $fixedAsset->calculateBookValue()
            ->save();

        return $depreciations->count();
    }

    protected function due(Builder $query): Builder
    {
        return $query->whereDate('booking_date', '<=', $this->getData('until'))
            ->undepreciated()
            ->beforeDisposal();
    }

    protected function hasUsableAccounts(FixedAsset $fixedAsset): bool
    {
        return $this->ledgerAccountExists(
            $fixedAsset->ledger_account_id,
            LedgerAccountTypeEnum::Asset,
            $fixedAsset->tenant_id
        )
            && $this->ledgerAccountExists(
                $fixedAsset->depreciation_ledger_account_id,
                LedgerAccountTypeEnum::Expense,
                $fixedAsset->tenant_id
            );
    }
}
