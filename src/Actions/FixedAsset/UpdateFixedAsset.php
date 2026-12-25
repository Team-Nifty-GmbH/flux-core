<?php

namespace FluxErp\Actions\FixedAsset;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\FixedAsset;
use FluxErp\Rulesets\FixedAsset\UpdateFixedAssetRuleset;
use FluxErp\Traits\Action\ValidatesFixedAsset;
use Illuminate\Validation\ValidationException;

class UpdateFixedAsset extends FluxAction
{
    use ValidatesFixedAsset;

    public static function models(): array
    {
        return [FixedAsset::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateFixedAssetRuleset::class;
    }

    public function performAction(): FixedAsset
    {
        $fixedAsset = resolve_static(FixedAsset::class, 'query')
            ->whereKey($this->getData('id'))
            ->lockForUpdate()
            ->firstOrFail();
        $fixedAsset->fill($this->getData());

        $this->ensureNotDisposed($fixedAsset);

        if ($this->changesSchedule($fixedAsset)) {
            $this->ensureNothingBooked($fixedAsset);

            $schedule = $this->validateFixedAsset($fixedAsset, []);
            $fixedAsset->depreciations()
                ->delete();

            $fixedAsset->depreciations()
                ->createMany($schedule);
        }

        $this->ensureBookedAttributesUnchanged($fixedAsset);

        $fixedAsset->save();
        $fixedAsset->calculateBookValue()
            ->save();

        return $fixedAsset->refresh();
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeExternalDepreciation();

        if (array_key_exists('order_id', $this->data) && is_null($this->getData('order_id'))) {
            $this->data['order_position_id'] ??= null;
        }

        $fixedAsset = resolve_static(FixedAsset::class, 'query')
            ->whereKey($this->getData('id'))
            ->first(['id', 'acquired_at', 'depreciation_starts_at']);

        if (array_key_exists('depreciation_starts_at', $this->data)) {
            $this->data['depreciation_starts_at'] ??= $this->getData('acquired_at')
                ?? $fixedAsset?->acquired_at?->toDateString();
        } elseif ($this->getData('externally_depreciated_until')) {
            $this->data['depreciation_starts_at'] = $fixedAsset?->depreciation_starts_at?->toDateString();
        }
    }

    protected function validateData(): void
    {
        parent::validateData();

        $fixedAsset = resolve_static(FixedAsset::class, 'query')
            ->whereKey($this->getData('id'))
            ->firstOrFail();
        $fixedAsset->fill($this->getData());

        $this->ensureNotDisposed($fixedAsset);

        $this->validateFixedAsset($fixedAsset, array_keys($this->getData()));

        if ($this->changesSchedule($fixedAsset)) {
            $this->ensureNothingBooked($fixedAsset);
        }

        $this->ensureBookedAttributesUnchanged($fixedAsset);

        if ($this->changesDepreciationStart($fixedAsset) || $this->changesExternalDepreciation($fixedAsset)) {
            $this->ensureExternalDepreciationStated($fixedAsset);
        }
    }

    protected function changesDepreciationStart(FixedAsset $fixedAsset): bool
    {
        return $fixedAsset->getOriginal('depreciation_starts_at')->format('Y-m')
            !== $fixedAsset->depreciation_starts_at->format('Y-m');
    }

    protected function changesExternalDepreciation(FixedAsset $fixedAsset): bool
    {
        return $fixedAsset->getOriginal('externally_depreciated_until')?->toDateString()
            !== $fixedAsset->externally_depreciated_until?->toDateString();
    }

    protected function changesOpeningBookValue(FixedAsset $fixedAsset): bool
    {
        $original = $fixedAsset->getRawOriginal('opening_book_value');
        $openingBookValue = data_get($fixedAsset->getAttributes(), 'opening_book_value');

        if (is_null($original) || is_null($openingBookValue)) {
            return $original !== $openingBookValue;
        }

        return bccomp((string) $original, (string) $openingBookValue, 2) !== 0;
    }

    protected function changesSchedule(FixedAsset $fixedAsset): bool
    {
        foreach (['acquisition_cost', 'residual_value'] as $attribute) {
            if (bccomp(
                (string) $fixedAsset->getRawOriginal($attribute),
                (string) data_get($fixedAsset->getAttributes(), $attribute),
                2
            ) !== 0) {
                return true;
            }
        }

        return $this->changesOpeningBookValue($fixedAsset)
            || (! is_null($fixedAsset->opening_book_value) && $this->changesExternalDepreciation($fixedAsset))
            || (int) $fixedAsset->getRawOriginal('useful_life_months')
                !== $fixedAsset->useful_life_months
            || (bool) $fixedAsset->getRawOriginal('is_rounded_yearly')
                !== $fixedAsset->is_rounded_yearly
            || $fixedAsset->getRawOriginal('depreciation_method_enum')
                !== $fixedAsset->depreciation_method_enum->value
            || $this->changesDepreciationStart($fixedAsset);
    }

    protected function ensureBookedAttributesUnchanged(FixedAsset $fixedAsset): void
    {
        $errors = [];

        foreach (['depreciation_ledger_account_id', 'ledger_account_id'] as $attribute) {
            if ((int) $fixedAsset->getRawOriginal($attribute) !== (int) $fixedAsset->getAttribute($attribute)) {
                $errors[$attribute] = [
                    'The ledger accounts cannot be changed once a depreciation has been booked.',
                ];
            }
        }

        if ($this->changesExternalDepreciation($fixedAsset)) {
            $errors['externally_depreciated_until'] = [
                'The externally depreciated month cannot be changed once a depreciation has been booked.',
            ];
        }

        if ($errors && $fixedAsset->hasBookedDepreciations()) {
            throw ValidationException::withMessages($errors)
                ->errorBag('updateFixedAsset');
        }
    }

    protected function ensureNotDisposed(FixedAsset $fixedAsset): void
    {
        if ($fixedAsset->getOriginal('disposed_at')
            && array_diff(
                array_keys($this->getData()),
                ['id', 'name', 'number', 'contact_id', 'order_id', 'order_position_id']
            )
        ) {
            throw ValidationException::withMessages([
                'id' => ['Revert the disposal before changing the fixed asset.'],
            ])
                ->errorBag('updateFixedAsset');
        }
    }

    protected function ensureNothingBooked(FixedAsset $fixedAsset): void
    {
        if ($fixedAsset->hasBookedDepreciations()) {
            throw ValidationException::withMessages([
                'id' => ['The depreciation schedule cannot be changed once a depreciation has been booked.'],
            ])
                ->errorBag('updateFixedAsset');
        }
    }
}
