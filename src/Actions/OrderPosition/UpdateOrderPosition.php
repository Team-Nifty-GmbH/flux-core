<?php

namespace FluxErp\Actions\OrderPosition;

use FluxErp\Actions\FluxAction;
use FluxErp\Actions\Product\CalculateProductConfigurationPrice;
use FluxErp\Helpers\Helper;
use FluxErp\Helpers\PriceHelper;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\Price;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\Tag;
use FluxErp\Rulesets\OrderPosition\UpdateOrderPositionRuleset;
use FluxErp\Support\ProductConfiguration\ConfigurationPositions;
use FluxErp\View\Printing\Order\FinalInvoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class UpdateOrderPosition extends FluxAction
{
    public static function models(): array
    {
        return [OrderPosition::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateOrderPositionRuleset::class;
    }

    public function performAction(): Model
    {
        $configuration = Arr::pull($this->data, 'configuration');
        $tags = Arr::pull($this->data, 'tags');
        $recalculateOrder = Arr::pull($this->data, 'recalculate_order', false);

        $orderPosition = resolve_static(OrderPosition::class, 'query')
            ->whereKey($this->data['id'] ?? null)
            ->firstOrNew();

        $order = resolve_static(Order::class, 'query')
            ->whereKey(data_get($this->data, 'order_id', $orderPosition->order_id))
            ->select(['id', 'tenant_id', 'price_list_id'])
            ->first();

        $this->data['tenant_id'] ??= $order->tenant_id;
        $this->data['price_list_id'] ??= $order->price_list_id;

        if ($orderPosition->exists
            && array_key_exists('sort_number', $this->data)
            && $this->getData('sort_number') != $orderPosition->sort_number
        ) {
            $orderPosition->closeSortGaps();
        }

        $orderPosition->fill($this->data);

        if ($orderPosition->exists
            && $orderPosition->isDirty('parent_id')
            && ! is_null($this->getData('sort_number'))
        ) {
            $orderPosition->sortOnSave();
        }

        $product = null;
        if ($orderPosition->isDirty('product_id') && $orderPosition->product_id) {
            $product = resolve_static(Product::class, 'query')
                ->whereKey($this->getData('product_id'))
                ->with([
                    'bundleProducts:id,name',
                ])
                ->first();

            $orderPosition->vat_rate_id = $orderPosition->isDirty('vat_rate_id') ?
                $orderPosition->vat_rate_id : $product->vat_rate_id;
            $orderPosition->name = $orderPosition->isDirty('name') ?
                $orderPosition->name : $product->name;
            $orderPosition->description = $orderPosition->isDirty('description') ?
                $orderPosition->description : $product->description;
            $orderPosition->product_number = $orderPosition->isDirty('product_number') ?
                $orderPosition->product_number : $product->product_number;
            $orderPosition->ean_code = $orderPosition->isDirty('ean_code') ?
                $orderPosition->ean_code : $product->ean_code;
            $orderPosition->unit_gram_weight = $orderPosition->isDirty('unit_gram_weight') ?
                $orderPosition->unit_gram_weight : $product->unit_gram_weight;
        }

        if ($orderPosition->isDirty(['product_id', 'price_list_id'])
            && $orderPosition->product_id
            && ! array_key_exists('unit_price', $this->data)
            && PriceHelper::make($product ?? $orderPosition->product)
                ->setPriceList(
                    resolve_static(PriceList::class, 'query')
                        ->whereKey($orderPosition->price_list_id)
                        ->first()
                )
                ->price()
        ) {
            $orderPosition->unit_net_price = null;
            $orderPosition->unit_gross_price = null;
        }

        $priceRelevantFields = [
            'amount',
            'unit_price',
            'discount_percentage',
            'discounts',
            'vat_rate_id',
            'product_id',
            'price_list_id',
            'is_net',
        ];

        if ($orderPosition->isDirty($priceRelevantFields)
            || array_intersect_key($this->data, array_flip($priceRelevantFields))
        ) {
            PriceCalculation::make($orderPosition, $this->data)->calculate();
        }

        unset($orderPosition->discounts, $orderPosition->unit_price);
        $orderPosition->save();

        if (array_key_exists('sort_number', $this->data)
            && ! $orderPosition->wasRecentlyCreated
            && ! $orderPosition->wasChanged(['parent_id', 'sort_number'])
        ) {
            $orderPosition->order->recalculateOrderPositionSlugPositions();
        }

        if (is_null($configuration)
            && $orderPosition->wasChanged('amount')
            && bccomp($orderPosition->amount ?? 0, 0) === 1
        ) {
            $children = resolve_static(OrderPosition::class, 'query')
                ->where('parent_id', $orderPosition->getKey())
                ->whereNotNull('amount')
                ->get();

            $previousAmount = data_get($orderPosition->getPrevious(), 'amount');
            $hasPreviousAmount = ! is_null($previousAmount) && bccomp($previousAmount, 0) === 1;

            foreach ($children as $child) {
                $amountBundle = $child->amount_bundle
                    ?? ($hasPreviousAmount ? bcdiv($child->amount, $previousAmount) : null);

                if (is_null($amountBundle)) {
                    continue;
                }

                UpdateOrderPosition::make([
                    'id' => $child->getKey(),
                    'amount' => bcmul($amountBundle, $orderPosition->amount),
                ])
                    ->validate()
                    ->execute();
            }
        }

        if (! is_null($configuration)) {
            $orderPosition->children()
                ->get()
                ->each(fn (OrderPosition $child) => $child->delete());

            resolve_static(
                ConfigurationPositions::class,
                'childrenFor',
                ['parent' => $orderPosition, 'configuration' => $configuration]
            )
                ->each(fn (OrderPosition $child) => $child->save());
        }

        if ($product?->bundleProducts?->isNotEmpty()) {
            $product = $orderPosition->product()->with('bundleProducts')->first();
            $sortNumber = $orderPosition->sort_number;
            $product->bundleProducts
                ->map(function (Product $bundleProduct) use ($orderPosition, &$sortNumber) {
                    $sortNumber++;

                    return [
                        'order_id' => $orderPosition->order_id,
                        'parent_id' => $orderPosition->getKey(),
                        'product_id' => $bundleProduct->id,
                        'tenant_id' => $orderPosition->tenant_id,
                        'vat_rate_id' => $bundleProduct->vat_rate_id,
                        'warehouse_id' => $orderPosition->warehouse_id,
                        'amount' => bcmul($bundleProduct->pivot->count, $orderPosition->amount),
                        'amount_bundle' => $bundleProduct->pivot->count,
                        'name' => $bundleProduct->name,
                        'product_number' => $bundleProduct->product_number,
                        'sort_number' => $sortNumber,
                        'purchase_price' => 0,
                        'vat_rate_percentage' => 0,
                        'is_net' => $orderPosition->is_net,
                        'is_free_text' => false,
                        'is_bundle_position' => true,
                    ];
                })
                ->each(function (array $bundleProduct): void {
                    CreateOrderPosition::make($bundleProduct)
                        ->validate()
                        ->execute();
                });
        }

        if (! is_null($tags)) {
            $orderPosition->syncTags(resolve_static(Tag::class, 'query')->whereKey($tags)->get());
        }

        if ($recalculateOrder) {
            $orderPosition->order
                ->calculatePrices()
                ->save();
        }

        return $orderPosition->withoutRelations()->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        if ($this->getData('id')) {
            $errors = [];
            $orderPosition = resolve_static(OrderPosition::class, 'query')
                ->whereKey($this->data['id'])
                ->with([
                    'product:id,is_configurable',
                    'order:id,tenant_id,contact_id,order_type_id,is_locked,price_list_id,vat_rate_id',
                    'order.orderType:id,order_type_enum',
                    'origin:id,order_id,amount',
                    'origin.order:id,order_type_id',
                    'origin.order.orderType:id,order_type_enum',
                ])
                ->first();

            if ($orderPosition->order->is_locked) {
                $errors += [
                    'is_locked' => ['Order is locked'],
                ];
            }

            $targetOrderId = (int) $this->getData('order_id');

            if ($targetOrderId && $targetOrderId !== (int) $orderPosition->order_id) {
                $targetOrder = resolve_static(Order::class, 'query')
                    ->whereKey($targetOrderId)
                    ->first(['id', 'tenant_id', 'is_locked']);

                if ($targetOrder?->is_locked) {
                    $errors += [
                        'is_locked' => ['Order is locked'],
                    ];
                }

                if ($targetOrder && $targetOrder->tenant_id !== $orderPosition->order->tenant_id) {
                    $errors += [
                        'order_id' => ['Order belongs to another tenant'],
                    ];
                }
            }

            // Check if new parent causes a cycle
            if (($this->data['parent_id'] ?? false)
                && Helper::checkCycle(OrderPosition::class, $orderPosition, $this->data['parent_id'])
            ) {
                $errors += [
                    'parent_id' => ['Cycle detected'],
                ];
            }

            if ($this->data['price_id'] ?? false) {
                // Check if the new price exists in the current price list

                if (resolve_static(Price::class, 'query')
                    ->whereKey($this->data['price_id'])
                    ->where(
                        'price_list_id',
                        '!=',
                        $this->data['price_list_id'] ?? $orderPosition->price_list_id
                    )
                    ->exists()
                ) {
                    $errors += [
                        'price_id' => ['Price not found in price list'],
                    ];
                }
            }

            if ($this->getData('credit_account_id')
                && ! resolve_static(ContactBankConnection::class, 'query')
                    ->whereKey($this->getData('credit_account_id'))
                    ->where('contact_id', $orderPosition->order->contact_id)
                    ->exists()
            ) {
                $errors += [
                    'credit_account_id' => [__('validation.exists', ['attribute' => 'credit_account_id'])],
                ];
            }

            // If order position has origin_position_id or is their parent, validate amount
            if (! data_get($this->data, 'is_free_text', $orderPosition->is_free_text)) {
                if (
                    $orderPosition->origin_position_id
                    && ! $orderPosition->origin->order->orderType->order_type_enum->isSubscription()
                ) {
                    $maxAmount = bcsub(
                        $orderPosition->origin->amount,
                        $orderPosition->siblings()
                            ->whereKeyNot($orderPosition->id)
                            ->leftJoin('order_positions AS descendants', function (JoinClause $join): void {
                                $join->on('order_positions.id', '=', 'descendants.origin_position_id')
                                    ->whereNull('descendants.deleted_at');
                            })
                            ->selectRaw(
                                'order_positions.id'
                                . ', order_positions.amount'
                                . ' - SUM(COALESCE(descendants.amount, 0)) AS siblingAmount'
                            )
                            ->groupBy('order_positions.id')
                            ->value('siblingAmount')
                    );

                    if (bccomp(data_get($this->data, 'amount', $orderPosition->amount), $maxAmount) === 1) {
                        throw ValidationException::withMessages([
                            'amount' => [
                                __('validation.max.numeric', ['attribute' => __('amount'), 'max' => $maxAmount]),
                            ],
                        ])->errorBag('updateOrderPosition');
                    }
                }

                if (
                    $orderPosition->descendants()->exists()
                    && ! $orderPosition->order->orderType->order_type_enum->isSubscription()
                    && ! in_array(
                        resolve_static(FinalInvoice::class, 'class'),
                        $orderPosition->order->getPrintViews(),
                        true
                    )
                ) {
                    $minAmount = $orderPosition->descendants()->sum('amount');

                    if (bccomp($minAmount, data_get($this->data, 'amount', $orderPosition->amount)) > 0) {
                        throw ValidationException::withMessages([
                            'amount' => [
                                __('validation.min.numeric', ['attribute' => __('amount'), 'min' => $minAmount]),
                            ],
                        ])->errorBag('updateOrderPosition');
                    }
                }
            }

            if (resolve_static(
                OrderPosition::class,
                'hasConfiguredParent',
                ['parentId' => $orderPosition->parent_id]
            )) {
                if ((array_key_exists('product_id', $this->data)
                        && (int) $this->data['product_id'] !== (int) $orderPosition->product_id)
                    || (array_key_exists('parent_id', $this->data)
                        && (int) $this->data['parent_id'] !== (int) $orderPosition->parent_id)
                ) {
                    $errors += [
                        'parent_id' => [
                            __('Configuration positions can only be changed through the configuration.'),
                        ],
                    ];
                }

                if (array_key_exists('amount_bundle', $this->data)
                    && bccomp(
                        $this->data['amount_bundle'] ?? 0,
                        $orderPosition->amount_bundle ?? 0
                    ) !== 0
                ) {
                    $errors += [
                        'amount_bundle' => [
                            __('Configuration positions can only be changed through the configuration.'),
                        ],
                    ];
                }

                if (array_key_exists('amount', $this->data)
                    && ! is_null($orderPosition->amount_bundle)
                    && bccomp($this->data['amount'] ?? 0, $orderPosition->amount ?? 0) !== 0
                    && bccomp(
                        $this->data['amount'] ?? 0,
                        bcmul(
                            $orderPosition->amount_bundle,
                            resolve_static(OrderPosition::class, 'query')
                                ->whereKey($orderPosition->parent_id)
                                ->value('amount') ?? 0
                        )
                    ) !== 0
                ) {
                    $errors += [
                        'amount' => [
                            __('Configuration positions can only be changed through the configuration.'),
                        ],
                    ];
                }
            }

            $isConfigured = (bool) $orderPosition->product?->is_configurable;
            $productId = (int) data_get($this->data, 'product_id', $orderPosition->product_id);
            $isFreeText = (bool) data_get(
                $this->data,
                'is_free_text',
                $orderPosition->is_free_text
            );

            if ($isConfigured && $productId !== (int) $orderPosition->product_id) {
                $errors += [
                    'product_id' => [__('The product of a configured position cannot be changed.')],
                ];
            }

            if ($isConfigured && $isFreeText !== (bool) $orderPosition->is_free_text) {
                $errors += [
                    'is_free_text' => [
                        __('The free text flag of a configured position cannot be changed.'),
                    ],
                ];
            }

            if (! $isFreeText
                && $productId !== (int) $orderPosition->product_id
                && resolve_static(Product::class, 'query')
                    ->whereKey($productId)
                    ->where('is_configurable', true)
                    ->exists()
            ) {
                $isConfigured = true;
                $this->data['configuration'] ??= [];
            }

            if (! is_null($this->getData('configuration'))) {
                if (! $isConfigured) {
                    $errors += [
                        'configuration' => [
                            __('Only configurable products accept a configuration.'),
                        ],
                    ];
                } elseif ($orderPosition->children()
                    ->where(
                        fn (Builder $query) => $query
                            ->whereHas('stockPostings')
                            ->orWhereHas('descendants')
                    )
                    ->exists()
                ) {
                    $errors += [
                        'configuration' => [
                            __('The configuration cannot be changed after stock was posted.'),
                        ],
                    ];
                } elseif (! $errors) {
                    $this->data['configuration'] = CalculateProductConfigurationPrice::make([
                        'product_id' => $productId,
                        'configuration' => $this->getData('configuration'),
                        'price_list_id' => $this->getData('price_list_id')
                            ?? $orderPosition->price_list_id
                            ?? $orderPosition->order->price_list_id,
                        'contact_id' => $orderPosition->order->contact_id,
                        'vat_rate_id' => $orderPosition->order->vat_rate_id,
                        'is_net' => data_get($this->data, 'is_net', $orderPosition->is_net),
                        'unit_price' => $this->getData('unit_price'),
                    ])
                        ->validate()
                        ->execute()['configuration'];
                }
            }

            if ($errors) {
                throw ValidationException::withMessages($errors)->errorBag('updateOrderPosition');
            }
        }
    }
}
