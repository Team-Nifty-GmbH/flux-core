<?php

namespace FluxErp\Actions\OrderPosition;

use FluxErp\Actions\FluxAction;
use FluxErp\Actions\Product\CalculateProductConfigurationPrice;
use FluxErp\Enums\BundleTypeEnum;
use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\Scopes\UserTenantScope;
use FluxErp\Models\Tag;
use FluxErp\Models\Tenant;
use FluxErp\Models\Warehouse;
use FluxErp\Rules\Numeric;
use FluxErp\Rulesets\OrderPosition\CreateOrderPositionRuleset;
use FluxErp\Support\ProductConfiguration\ConfigurationPositions;
use FluxErp\Traits\CalculatesPositionAvailability;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreateOrderPosition extends FluxAction
{
    use CalculatesPositionAvailability;

    public static function models(): array
    {
        return [OrderPosition::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateOrderPositionRuleset::class;
    }

    public function performAction(): OrderPosition
    {
        $tags = Arr::pull($this->data, 'tags', []);
        $recalculateOrder = Arr::pull($this->data, 'recalculate_order', false);
        $configuration = Arr::pull($this->data, 'configuration');
        $order = resolve_static(Order::class, 'query')
            ->with(['orderType:id,order_type_enum', 'priceList:id,is_net'])
            ->whereKey($this->getData('order_id'))
            ->first();
        $orderPosition = app(OrderPosition::class);

        $this->data['is_net'] ??= $this->getData('priceList.is_net')
            ?? data_get($order, 'priceList.is_net')
            ?? data_get(resolve_static(PriceList::class, 'default'), 'is_net');
        $this->data['tenant_id'] ??= data_get($order, 'tenant_id')
            ?? resolve_static(Tenant::class, 'default')?->getKey();
        $this->data['price_list_id'] ??= data_get($order, 'price_list_id')
            ?? resolve_static(PriceList::class, 'default')?->getKey();
        $this->data['vat_rate_id'] = data_get($order, 'vat_rate_id') ?? data_get($this->data, 'vat_rate_id');

        if (data_get($order, 'vat_rate_id')) {
            unset($this->data['vat_rate_percentage']);
        }

        if (is_int($this->getData('sort_number'))) {
            $currentHighestSortNumber = resolve_static(OrderPosition::class, 'query')
                ->where('order_id', $this->getData('order_id'))
                ->max('sort_number');
            $this->data['sort_number'] = min($this->getData('sort_number'), $currentHighestSortNumber + 1);

            $orderPosition->sortable['sort_when_creating'] = false;
            resolve_static(OrderPosition::class, 'query')
                ->where('order_id', $this->getData('order_id'))
                ->where('sort_number', '>=', $this->getData('sort_number'))
                ->increment('sort_number');
        }

        if ($order->orderType->order_type_enum->isPurchase() && is_null($this->getData('ledger_account_id'))) {
            $this->data['ledger_account_id'] = $order->contact->expense_ledger_account_id;
        }

        $product = null;
        if ($this->getData('product_id')) {
            $product = resolve_static(Product::class, 'query')
                ->whereKey($this->getData('product_id'))
                ->with([
                    'bundleProducts:id,name',
                    'vatRate:id,rate_percentage',
                ])
                ->first();

            if ($order->language_id) {
                $product->localize($order->language_id);
            }

            data_set($this->data, 'name', $product->name, false);
            data_set($this->data, 'description', $product->description, false);
            data_set($this->data, 'product_number', $product->product_number, false);
            data_set($this->data, 'ean_code', $product->ean, false);
            data_set($this->data, 'unit_gram_weight', $product->weight_gram, false);

            if (
                ! $order->orderType->order_type_enum->isPurchase()
                && is_null($this->getData('ledger_account_id'))
                && $product->ledger_account_id
            ) {
                $this->data['ledger_account_id'] = resolve_static(LedgerAccount::class, 'query')
                    ->withoutGlobalScope(UserTenantScope::class)
                    ->whereIn(
                        'number',
                        resolve_static(LedgerAccount::class, 'query')
                            ->withoutGlobalScope(UserTenantScope::class)
                            ->whereKey($product->ledger_account_id)
                            ->select('number')
                            ->toBase()
                    )
                    ->where('ledger_account_type_enum', LedgerAccountTypeEnum::Revenue)
                    ->where('tenant_id', $this->getData('tenant_id'))
                    ->value('id');
            }

            if (! $this->getData('origin_position_id') && $product->bundle_type_enum === BundleTypeEnum::Group) {
                $this->data['is_free_text'] = true;
            }

            $vatRatePercentage = $this->getData('vat_rate_percentage');

            if (
                is_null($this->getData('vat_rate_id'))
                && ! $this->getData('is_free_text')
                && (
                    is_null($vatRatePercentage)
                    || bccomp($vatRatePercentage, $product->vatRate?->rate_percentage ?? 0) === 0
                )
            ) {
                $this->data['vat_rate_id'] = $product->vat_rate_id;
            }
        }

        if (! is_numeric($this->getData('amount')) && ! $this->getData('is_free_text')) {
            $this->data['amount'] = 1;
        }

        $orderPosition->fill($this->data);

        if (! $this->getData('is_free_text')) {
            PriceCalculation::make($orderPosition, $this->data)->calculate();
        }
        unset($orderPosition->discounts, $orderPosition->unit_price);

        $orderPosition->save();

        if ($product?->bundleProducts?->isNotEmpty()) {
            $product = $orderPosition->product()->with('bundleProducts')->first();

            if ($order->language_id) {
                $product->bundleProducts->localize($order->language_id);
            }

            $product->bundleProducts
                ->map(function (Product $bundleProduct) use ($orderPosition) {
                    return [
                        'order_id' => $orderPosition->order_id,
                        'parent_id' => $orderPosition->id,
                        'product_id' => $bundleProduct->id,
                        'tenant_id' => $orderPosition->tenant_id,
                        'vat_rate_id' => $bundleProduct->vat_rate_id,
                        'warehouse_id' => $orderPosition->warehouse_id,
                        'amount' => bcmul($bundleProduct->pivot->count, $orderPosition->amount),
                        'amount_bundle' => $bundleProduct->pivot->count,
                        'name' => $bundleProduct->name,
                        'product_number' => $bundleProduct->product_number,
                        'purchase_price' => 0,
                        'vat_rate_percentage' => 0,
                        'is_net' => $orderPosition->is_net ?? false,
                        'is_free_text' => false,
                        'is_bundle_position' => ! data_get($this->data, 'is_free_text'),
                    ];
                })
                ->each(function (array $bundleProduct): void {
                    CreateOrderPosition::make($bundleProduct)
                        ->validate()
                        ->execute();
                });
        }

        if (! is_null($configuration) && $product?->is_configurable) {
            resolve_static(
                ConfigurationPositions::class,
                'childrenFor',
                ['parent' => $orderPosition, 'configuration' => $configuration]
            )
                ->each(fn (OrderPosition $child) => $child->save());
        }

        if ($tags) {
            $orderPosition->attachTags(resolve_static(Tag::class, 'query')->whereKey($tags)->get());
        }

        if ($recalculateOrder) {
            $orderPosition->order
                ->calculatePrices()
                ->save();
        }

        return $orderPosition->withoutRelations()->fresh();
    }

    public function setRulesFromRulesets(): static
    {
        return parent::setRulesFromRulesets()
            ->mergeRules([
                'vat_rate_percentage' => [
                    Rule::excludeIf(
                        $this->getData('is_free_text', false)
                        || $this->getData('is_bundle_position', false)
                        || $this->getData('vat_rate_id', false)
                    ),
                    Rule::requiredIf(
                        ! $this->getData('is_free_text', false)
                        && ! $this->getData('is_bundle_position', false)
                        && ! $this->getData('vat_rate_id', false)
                        && ! $this->getData('product_id', false)
                    ),
                    app(Numeric::class),
                ],
            ]);
    }

    protected function prepareForValidation(): void
    {
        $this->data['warehouse_id'] ??= resolve_static(Warehouse::class, 'default')?->getKey();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $errors = [];
        $order = resolve_static(Order::class, 'query')
            ->whereKey($this->getData('order_id'))
            ->first();

        if ($order->is_locked) {
            $errors += [
                'is_locked' => ['Order is locked'],
            ];
        }

        if ($this->getData('credit_account_id')
            && ! resolve_static(ContactBankConnection::class, 'query')
                ->whereKey($this->getData('credit_account_id'))
                ->where('contact_id', $order->contact_id)
                ->exists()
        ) {
            $errors += [
                'credit_account_id' => [__('validation.exists', ['attribute' => 'credit_account_id'])],
            ];
        }

        // Only allow creation of order_position if exists in parent order and amount not greater than totalAmount
        if (! $this->getData('is_free_text') && ! $this->getData('is_bundle_position')) {
            if ($order?->parent_id
                && in_array($order->orderType->order_type_enum, [OrderTypeEnum::Retoure, OrderTypeEnum::SplitOrder])
            ) {
                if (! $originPositionId = $this->getData('origin_position_id')) {
                    $errors += [
                        'origin_position_id' => [__('validation.required', ['attribute' => 'origin_position_id'])],
                    ];
                } elseif (! resolve_static(OrderPosition::class, 'query')
                    ->whereKey($originPositionId)
                    ->where('order_id', $order->parent_id)
                    ->exists()
                ) {
                    $errors += [
                        'origin_position_id' => ['Order position does not exists in parent order.'],
                    ];
                } else {
                    $maxAmount = data_get(
                        array_find(
                            $this->calculateMaxAmounts(
                                DB::select(
                                    'WITH RECURSIVE siblings AS (
                                    SELECT id, origin_position_id, signed_amount
                                    FROM order_positions
                                    WHERE id = ' . $originPositionId
                                    . ' AND order_id = ' . $order->parent_id
                                    . ' AND deleted_at IS NULL'
                                    . ' UNION ALL
                                    SELECT op.id, op.origin_position_id, op.signed_amount
                                    FROM order_positions op
                                    INNER JOIN siblings s ON s.id = op.origin_position_id
                                    WHERE op.deleted_at IS NULL
                                )
                                SELECT * FROM siblings'
                                )
                            ),
                            fn (array $value) => $value['id'] === $originPositionId
                        ),
                        'signed_amount'
                    );

                    if (bccomp($this->getData('amount') ?? 1, $maxAmount ?? 0) === 1) {
                        $errors += [
                            'amount' => [
                                __('validation.max.numeric', ['attribute' => __('amount'), 'max' => $maxAmount]),
                            ],
                        ];
                    }
                }
            }
        }

        $product = $this->getData('product_id')
            ? resolve_static(Product::class, 'query')
                ->whereKey($this->getData('product_id'))
                ->first()
            : null;

        if ($this->getData('configuration') && ! $product?->is_configurable) {
            $errors += [
                'configuration' => [__('Only configurable products accept a configuration.')],
            ];
        }

        if ($this->getData('configuration') && $this->getData('is_free_text')) {
            $errors['configuration'] = [__('A free text position cannot carry a configuration.')];
        }

        if (! $this->getData('created_from_id')
            && resolve_static(
                OrderPosition::class,
                'hasConfiguredParent',
                ['parentId' => $this->getData('parent_id')]
            )
        ) {
            $errors += [
                'parent_id' => [
                    __('Configuration positions can only be changed through the configuration.'),
                ],
            ];
        }

        if (! $errors && $product?->is_configurable && ! $this->getData('is_free_text')) {
            if (is_null($this->getData('configuration')) && ! $this->getData('created_from_id')) {
                $this->data['configuration'] = $product->defaultConfiguration();
            }

            if (! is_null($this->getData('configuration'))) {
                $this->data['configuration'] = CalculateProductConfigurationPrice::make([
                    'product_id' => $product->getKey(),
                    'configuration' => $this->getData('configuration'),
                    'price_list_id' => $this->getData('price_list_id') ?? $order->price_list_id,
                    'contact_id' => $order->contact_id,
                    'vat_rate_id' => $order->vat_rate_id,
                    'is_net' => $this->getData('is_net'),
                    'unit_price' => $this->getData('unit_price'),
                ])
                    ->validate()
                    ->execute()['configuration'];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)->errorBag('createOrderPosition');
        }
    }
}
