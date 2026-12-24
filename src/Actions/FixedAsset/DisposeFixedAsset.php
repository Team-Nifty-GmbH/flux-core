<?php

namespace FluxErp\Actions\FixedAsset;

use Carbon\Carbon;
use FluxErp\Actions\FluxAction;
use FluxErp\Actions\LedgerBooking\CreateLedgerBooking;
use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Models\FixedAsset;
use FluxErp\Rulesets\FixedAsset\DisposeFixedAssetRuleset;
use FluxErp\Traits\Action\ValidatesFixedAsset;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DisposeFixedAsset extends FluxAction
{
    use ValidatesFixedAsset;

    public static function models(): array
    {
        return [FixedAsset::class];
    }

    protected function getRulesets(): string|array
    {
        return DisposeFixedAssetRuleset::class;
    }

    public function performAction(): FixedAsset
    {
        $fixedAsset = resolve_static(FixedAsset::class, 'query')
            ->whereKey($this->getData('fixed_asset_id'))
            ->lockForUpdate()
            ->firstOrFail();

        $this->ensureDisposable($fixedAsset);

        $fixedAsset->fill([
            'disposed_at' => $this->getData('disposed_at'),
            'disposal_ledger_account_id' => $this->getData('disposal_ledger_account_id'),
        ]);
        $fixedAsset->save();

        BookFixedAssetDepreciations::make([
            'fixed_asset_id' => $fixedAsset->getKey(),
            'until' => Carbon::parse($this->getData('disposed_at'))
                ->endOfMonth()
                ->toDateString(),
        ])
            ->validate()
            ->execute();

        $fixedAsset->refresh()
            ->calculateBookValue()
            ->save();

        if (bccomp($fixedAsset->getRawOriginal('book_value'), '0', 2) === 1) {
            $ledgerBooking = CreateLedgerBooking::make([
                'tenant_id' => $fixedAsset->tenant_id,
                'credit_ledger_account_id' => $fixedAsset->ledger_account_id,
                'debit_ledger_account_id' => $fixedAsset->disposal_ledger_account_id,
                'source_type' => $fixedAsset->getMorphClass(),
                'source_id' => $fixedAsset->getKey(),
                'amount' => $fixedAsset->getRawOriginal('book_value'),
                'booking_date' => $fixedAsset
                    ->determineBookingDate($fixedAsset->disposed_at)
                    ->toDateString(),
                'booking_text' => Str::limit(
                    trim(__('Disposal') . ' ' . $fixedAsset->number . ' ' . $fixedAsset->name),
                    255,
                    ''
                ),
            ])
                ->validate()
                ->execute();

            $fixedAsset->disposalLedgerBooking()
                ->associate($ledgerBooking);
            $fixedAsset->calculateBookValue()
                ->save();
        }

        return $fixedAsset->refresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $this->ensureDisposable(
            resolve_static(FixedAsset::class, 'query')
                ->whereKey($this->getData('fixed_asset_id'))
                ->firstOrFail()
        );
    }

    protected function ensureDisposable(FixedAsset $fixedAsset): void
    {
        $errors = [];

        if ($fixedAsset->disposed_at) {
            $errors['fixed_asset_id'][] = 'The fixed asset has already been disposed of.';
        }

        $disposedAt = Carbon::parse($this->getData('disposed_at'));

        if ($disposedAt->lt($fixedAsset->acquired_at)) {
            $errors['disposed_at'][] = 'The disposal cannot be before the acquisition.';
        }

        if ($fixedAsset->externally_depreciated_until
            && $disposedAt->copy()
                ->endOfMonth()
                ->lt($fixedAsset->externally_depreciated_until)
        ) {
            $errors['disposed_at'][] = 'The disposal cannot be before the months depreciated elsewhere.';
        }

        if ($fixedAsset->depreciations()
            ->booked()
            ->whereDate('booking_date', '>', $disposedAt->copy()->endOfMonth())
            ->exists()
        ) {
            $errors['disposed_at'][] = 'Reverse the depreciations booked after the disposal month first.';
        }

        foreach ([
            'disposal_ledger_account_id' => [
                $this->getData('disposal_ledger_account_id'),
                LedgerAccountTypeEnum::Expense,
                __('Disposal Account'),
            ],
            'ledger_account_id' => [
                $fixedAsset->ledger_account_id,
                LedgerAccountTypeEnum::Asset,
                __('Fixed Asset Account'),
            ],
        ] as $attribute => [$ledgerAccountId, $type, $label]) {
            if (! $this->ledgerAccountExists($ledgerAccountId, $type, $fixedAsset->tenant_id)) {
                $errors[$attribute][] = __(
                    'The selected :attribute must be a :type account of the fixed asset tenant.',
                    ['attribute' => $label, 'type' => __($type->name)]
                );
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)
                ->errorBag('disposeFixedAsset');
        }
    }
}
