<?php

namespace FluxErp\Traits\Action;

use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Models\Contact;
use FluxErp\Models\FixedAsset;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\Scopes\UserTenantScope;
use FluxErp\Support\Calculation\DepreciationScheduleGenerator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

trait ValidatesFixedAsset
{
    protected function ensureExternalDepreciationStated(FixedAsset $fixedAsset): void
    {
        if (! $fixedAsset->externally_depreciated_until
            && $fixedAsset->depreciation_starts_at->lt(now()->startOfYear())
        ) {
            throw ValidationException::withMessages([
                'externally_depreciated_until' => [
                    'State until when the fixed asset was depreciated elsewhere if its depreciation started before the current year.',
                ],
            ])
                ->errorBag(Str::camel(class_basename($this)));
        }
    }

    protected function ledgerAccountExists(
        int|string|null $ledgerAccountId,
        LedgerAccountTypeEnum $type,
        int|string|null $tenantId
    ): bool {
        return resolve_static(LedgerAccount::class, 'query')
            ->withoutGlobalScope(UserTenantScope::class)
            ->whereKey($ledgerAccountId)
            ->where('tenant_id', $tenantId)
            ->where('ledger_account_type_enum', $type)
            ->exists();
    }

    protected function normalizeExternalDepreciation(): void
    {
        $externallyDepreciatedUntil = $this->getData('externally_depreciated_until');

        if ($externallyDepreciatedUntil && strtotime($externallyDepreciatedUntil) !== false) {
            $this->data['externally_depreciated_until'] = Carbon::parse($externallyDepreciatedUntil)
                ->endOfMonth()
                ->toDateString();
        }
    }

    protected function validateFixedAsset(FixedAsset $fixedAsset, array $keys): array
    {
        $attributes = $fixedAsset->getAttributes();
        $tenantId = data_get($attributes, 'tenant_id');
        $errors = [];

        if (in_array('contact_id', $keys)
            && ! is_null(data_get($attributes, 'contact_id'))
            && resolve_static(Contact::class, 'query')
                ->whereKey(data_get($attributes, 'contact_id'))
                ->whereHasTenant($tenantId)
                ->doesntExist()
        ) {
            $errors['contact_id'] = [
                __(
                    'The selected :attribute must belong to the fixed asset tenant.',
                    ['attribute' => __('Supplier')]
                ),
            ];
        }

        foreach ([
            'ledger_account_id' => [LedgerAccountTypeEnum::Asset, __('Fixed Asset Account')],
            'depreciation_ledger_account_id' => [
                LedgerAccountTypeEnum::Expense,
                __('Depreciation Account'),
            ],
        ] as $attribute => [$type, $label]) {
            if (in_array($attribute, $keys)
                && ! $this->ledgerAccountExists(data_get($attributes, $attribute), $type, $tenantId)
            ) {
                $errors[$attribute] = [
                    __(
                        'The selected :attribute must be a :type account of the fixed asset tenant.',
                        [
                            'attribute' => $label,
                            'type' => __($type->name),
                        ]
                    ),
                ];
            }
        }

        if (in_array('order_id', $keys)
            && ! is_null(data_get($attributes, 'order_id'))
            && resolve_static(Order::class, 'query')
                ->withoutGlobalScope(UserTenantScope::class)
                ->whereKey(data_get($attributes, 'order_id'))
                ->where('tenant_id', $tenantId)
                ->doesntExist()
        ) {
            $errors['order_id'] = [
                __(
                    'The selected :attribute must belong to the fixed asset tenant.',
                    ['attribute' => __('Purchase Order')]
                ),
            ];
        }

        if (array_intersect(['order_id', 'order_position_id'], $keys)
            && ! is_null(data_get($attributes, 'order_position_id'))
            && resolve_static(OrderPosition::class, 'query')
                ->withoutGlobalScope(UserTenantScope::class)
                ->whereKey(data_get($attributes, 'order_position_id'))
                ->where('tenant_id', $tenantId)
                ->when(
                    ! is_null(data_get($attributes, 'order_id')),
                    fn (Builder $query): Builder => $query->where(
                        'order_id',
                        data_get($attributes, 'order_id')
                    )
                )
                ->doesntExist()
        ) {
            $errors['order_position_id'] = [
                __(
                    'The selected :attribute must belong to the order of the fixed asset.',
                    ['attribute' => __('Order Position')]
                ),
            ];
        }

        if (bccomp(
            (string) data_get($attributes, 'residual_value'),
            (string) data_get($attributes, 'acquisition_cost'),
            2
        ) !== -1) {
            $errors['residual_value'] = ['The residual value must be lower than the acquisition cost.'];
        }

        $openingBookValue = data_get($attributes, 'opening_book_value');

        if (! is_null($openingBookValue)) {
            if (is_null($fixedAsset->externally_depreciated_until)) {
                $errors['opening_book_value'][] = 'The opening book value requires the date the asset has been depreciated elsewhere until.';
            }

            if (bccomp(
                (string) $openingBookValue,
                (string) data_get($attributes, 'acquisition_cost'),
                2
            ) === 1) {
                $errors['opening_book_value'][] = 'The opening book value cannot be higher than the acquisition cost.';
            }

            if (bccomp(
                (string) $openingBookValue,
                (string) data_get($attributes, 'residual_value'),
                2
            ) === -1) {
                $errors['opening_book_value'][] = 'The opening book value cannot be lower than the residual value.';
            }
        }

        if ($fixedAsset->depreciation_starts_at->lt($fixedAsset->acquired_at)) {
            $errors['depreciation_starts_at'] = ['The depreciation cannot start before the acquisition.'];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)
                ->errorBag(Str::camel(class_basename($this)));
        }

        try {
            return app(DepreciationScheduleGenerator::class)->generate(
                data_get($attributes, 'acquisition_cost'),
                data_get($attributes, 'residual_value'),
                $fixedAsset->useful_life_months,
                $fixedAsset->depreciation_method_enum->value,
                $fixedAsset->depreciation_starts_at,
                $openingBookValue,
                $fixedAsset->externally_depreciated_until,
                (bool) $fixedAsset->is_rounded_yearly,
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'useful_life_months' => [$e->getMessage()],
            ])
                ->errorBag(Str::camel(class_basename($this)));
        }
    }
}
