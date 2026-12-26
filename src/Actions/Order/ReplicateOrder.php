<?php

namespace FluxErp\Actions\Order;

use FluxErp\Actions\Discount\CreateDiscount;
use FluxErp\Actions\FluxAction;
use FluxErp\Actions\OrderPosition\CreateOrderPosition;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\AddressType;
use FluxErp\Models\Contact;
use FluxErp\Models\Discount;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Rulesets\Order\ReplicateOrderRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReplicateOrder extends FluxAction
{
    public static function models(): array
    {
        return [Order::class];
    }

    protected function getRulesets(): string|array
    {
        return ReplicateOrderRuleset::class;
    }

    public function performAction(): Order
    {
        $getOrderPositionsFromOrigin = is_null(data_get($this->data, 'order_positions'));

        $orderTypeEnum = resolve_static(OrderType::class, 'query')
            ->whereKey($this->getData('order_type_id'))
            ->value('order_type_enum');

        $originalOrder = resolve_static(Order::class, 'query')
            ->whereKey($this->getData('id'))
            ->when(
                $getOrderPositionsFromOrigin,
                fn (Builder $query) => $query->with([
                    'orderPositions' => fn (HasMany $query) => $query
                        ->where('is_bundle_position', false)
                        ->orderBy('slug_position'),
                ])
            )
            ->firstOrFail();

        $orderData = array_merge(
            $originalOrder->toArray(),
            $this->getData(),
        );

        unset(
            $orderData['id'],
            $orderData['uuid'],
            $orderData['agent_id'],
            $orderData['contact_bank_connection_id'],
            $orderData['parent_id'],
            $orderData['address_invoice'],
            $orderData['address_delivery'],
            $orderData['state'],
            $orderData['payment_state'],
            $orderData['delivery_state'],
            $orderData['contract_total_amount'],
            $orderData['payment_reminder_current_level'],
            $orderData['payment_reminder_next_date'],
            $orderData['invoice_number'],
            $orderData['invoice_date'],
            $orderData['order_number'],
            $orderData['order_date'],
            $orderData['is_locked'],
            $orderData['is_imported'],
            $orderData['is_confirmed'],
            $orderData['is_paid'],
        );

        if (
            $originalOrder['contact_id'] === $orderData['contact_id']
            && in_array(
                $orderTypeEnum,
                [OrderTypeEnum::SplitOrder, OrderTypeEnum::Retoure, OrderTypeEnum::Refund]
            )
        ) {
            $orderData['parent_id'] = data_get($originalOrder, 'id');
        }

        if ($originalOrder['contact_id'] !== $orderData['contact_id']) {
            $orderData['vat_rate_id'] = null;
        }

        $orderData['created_from_id'] = data_get($originalOrder, 'id');

        $order = CreateOrder::make($orderData)
            ->checkPermission()
            ->validate()
            ->execute();

        // Documents that continue the original order keep its vat rate, a rate passed for a new one wins
        $keepsVatRate = in_array($orderTypeEnum, [OrderTypeEnum::Retoure, OrderTypeEnum::Refund])
            || (
                is_null($this->getData('vat_rate_id'))
                && ($orderTypeEnum === OrderTypeEnum::SplitOrder || $this->getData('set_new_as_parent'))
            );

        if (
            $keepsVatRate
            && $originalOrder->contact_id === $order->contact_id
            && $order->vat_rate_id !== $originalOrder->vat_rate_id
        ) {
            $order->vat_rate_id = $originalOrder->vat_rate_id;
            $order->save();
        }

        $multiplier = $order->orderType->order_type_enum->multiplier();
        $this->replicateDiscounts(
            modelType: morph_alias(Order::class),
            fromModelId: $originalOrder->getKey(),
            toModelId: $order->getKey(),
            multiplier: $multiplier
        );

        if (! $getOrderPositionsFromOrigin) {
            $replicateOrderPositions = collect($this->data['order_positions']);
            $orderPositions = resolve_static(OrderPosition::class, 'query')
                ->whereKey(array_column($this->data['order_positions'], 'id'))
                ->where('is_bundle_position', false)
                ->orderBy('slug_position')
                ->get()
                ->map(function (OrderPosition $orderPosition) use ($replicateOrderPositions, $orderTypeEnum): array {
                    $position = $replicateOrderPositions->first(
                        fn (array $item): bool => data_get($item, 'id') === $orderPosition->getKey()
                    );

                    $orderPosition->origin_position_id = in_array(
                        $orderTypeEnum,
                        [OrderTypeEnum::SplitOrder, OrderTypeEnum::Retoure]
                    )
                        ? $orderPosition->getKey()
                        : null;

                    $originalAmount = $orderPosition->amount;
                    $orderPosition->amount = data_get($position, 'amount');

                    $array = $orderPosition->toArray();
                    $array['original_amount'] = $originalAmount;

                    return $array;
                })
                ->all();
        } else {
            if (in_array($orderTypeEnum, [OrderTypeEnum::SplitOrder, OrderTypeEnum::Retoure])) {
                $orderPositions = array_map(
                    function (array $position): array {
                        $position['origin_position_id'] = data_get($position, 'id');

                        return $position;
                    },
                    $originalOrder->orderPositions?->toArray() ?? []
                );
            } else {
                $orderPositions = array_map(
                    function (array $position): array {
                        $position['origin_position_id'] = null;

                        return $position;
                    },
                    $originalOrder->orderPositions?->toArray() ?? []
                );
            }
        }

        $positionIdMap = [];
        resolve_static(OrderPosition::class, 'withoutSlugPositionRecalculation', [
            function () use ($orderPositions, $order, &$positionIdMap): void {
                foreach ($orderPositions as $orderPosition) {
                    $orderPosition['order_id'] = $order->id;

                    if ($parentId = data_get($orderPosition, 'parent_id')) {
                        $orderPosition['parent_id'] = $positionIdMap[$parentId] ?? null;
                    }

                    $originalPositionId = data_get($orderPosition, 'id');
                    $orderPosition['created_from_id'] = $originalPositionId;

                    if (
                        ! data_get($orderPosition, 'is_free_text')
                        && is_null(data_get($orderPosition, 'discount_percentage'))
                    ) {
                        $originalAmount = data_get($orderPosition, 'original_amount')
                            ?? data_get($orderPosition, 'amount')
                            ?? 0;

                        if (data_get($orderPosition, 'is_net')) {
                            $originalTotal = bcabs(data_get($orderPosition, 'total_net_price') ?? 0);
                            $expectedOriginalTotal = bcmul(
                                data_get($orderPosition, 'unit_net_price') ?? 0,
                                $originalAmount
                            );
                        } else {
                            $originalTotal = bcabs(data_get($orderPosition, 'total_gross_price') ?? 0);
                            $expectedOriginalTotal = bcmul(
                                data_get($orderPosition, 'unit_gross_price') ?? 0,
                                $originalAmount
                            );
                        }

                        if (bccomp($expectedOriginalTotal, 0) === 1
                            && bccomp($expectedOriginalTotal, $originalTotal) !== 0
                        ) {
                            $orderPosition['discount_percentage'] = diff_percentage($expectedOriginalTotal, $originalTotal);
                        }
                    }

                    unset(
                        $orderPosition['id'],
                        $orderPosition['uuid'],
                        $orderPosition['sort_number'],
                        $orderPosition['amount_packed_products'],
                        $orderPosition['original_amount'],
                        $orderPosition['total_net_price'],
                        $orderPosition['total_gross_price'],
                    );

                    if (! data_get($orderPosition, 'is_free_text')) {
                        $orderPosition['unit_price'] = data_get($orderPosition, 'is_net')
                            ? data_get($orderPosition, 'unit_net_price')
                            : data_get($orderPosition, 'unit_gross_price');
                    }

                    $newPosition = CreateOrderPosition::make($orderPosition)
                        ->checkPermission()
                        ->validate()
                        ->execute();

                    $positionIdMap[$originalPositionId] = $newPosition->getKey();

                    $this->replicateDiscounts(
                        modelType: morph_alias(OrderPosition::class),
                        fromModelId: $originalPositionId,
                        toModelId: $newPosition->getKey(),
                    );
                }
            },
        ]);

        $order->recalculateOrderPositionSlugPositions();

        $order->calculatePrices()->save();

        if ($this->getData('set_new_as_parent')) {
            $originalOrder->parent_id = $order->id;
            $originalOrder->save();
        }

        return $order->withoutRelations()->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $errors = [];
        $order = resolve_static(Order::class, 'query')
            ->whereKey($this->getData('id'))
            ->with([
                'orderType:id,order_type_enum',
            ])
            ->first(['id', 'contact_id', 'order_type_id', 'tenant_id', 'invoice_number']);
        $tenantId = $order->tenant_id;
        $hasTenants = [
            'contact_id' => Contact::class,
            'address_invoice_id' => Address::class,
            'address_delivery_id' => Address::class,
            'order_type_id' => OrderType::class,
            'payment_type_id' => PaymentType::class,
            'addresses.*.address_id' => Address::class,
            'addresses.*.address_type_id' => AddressType::class,
        ];

        foreach ($hasTenants as $key => $class) {
            $values = $this->getData($key);
            if (! $values) {
                continue;
            }

            $values = Arr::wrap($values);
            foreach ($values as $index => $value) {
                if (resolve_static($class, 'query')
                    ->whereKey($value)
                    ->whereHasTenant($tenantId)
                    ->doesntExist()
                ) {
                    $errors += [
                        str_replace('*', $index, $key) => [
                            Str::headline(morph_alias($class)) . ' not found on given tenant.',
                        ],
                    ];
                }
            }
        }

        $orderTypeEnum = resolve_static(OrderType::class, 'query')
            ->whereKey($this->getData('order_type_id'))
            ->value('order_type_enum');

        // Disallow creation of split-orders if order has an invoice_number
        if ($orderTypeEnum === OrderTypeEnum::SplitOrder
            && (
                $order->orderType->order_type_enum !== OrderTypeEnum::Order
                || $order->invoice_number
            )
        ) {
            $errors += [
                'order_type_id' => ['Unable to create split-order on given parent order.'],
            ];
        }

        // Disallow creation of retoures/refunds if order doesn't have an invoice number
        if (in_array($orderTypeEnum, [OrderTypeEnum::Retoure, OrderTypeEnum::Refund])
            && (
                ! in_array(
                    $order->orderType->order_type_enum,
                    [OrderTypeEnum::Order, OrderTypeEnum::SplitOrder]
                )
                || ! $order->invoice_number
            )
        ) {
            $errors += [
                'order_type_id' => ['Unable to create a retoure or refund on given parent order.'],
            ];
        }

        $orderPositions = data_get($this->data, 'order_positions', []);
        $ids = array_column($orderPositions ?? [], 'id');

        if ($this->getData('set_new_as_parent')
            && resolve_static(Order::class, 'query')
                ->whereKey($this->getData('id'))
                ->whereNotNull('parent_id')
                ->exists()
        ) {
            $errors += [
                'set_new_as_parent' => ['The given order already has a parent.'],
            ];
        }

        if (count($ids) !== count(array_unique($ids))) {
            $errors += [
                'order_positions' => ['No duplicate order position ids allowed.'],
            ];
        }

        if ($orderPositions) {
            if (resolve_static(OrderPosition::class, 'query')
                ->whereKey($ids)
                ->where('order_id', '!=', $this->data['id'])
                ->exists()
            ) {
                $errors += [
                    'order_positions' => ['Only order positions from given order allowed.'],
                ];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)
                ->errorBag('replicateOrder');
        }
    }

    protected function replicateDiscounts(
        string $modelType,
        int|string $fromModelId,
        int|string $toModelId,
        int $multiplier = 1
    ): void {
        resolve_static(Discount::class, 'query')
            ->where('model_type', $modelType)
            ->where('model_id', $fromModelId)
            ->get()
            ->each(function (Discount $discount) use ($modelType, $toModelId, $multiplier): void {
                CreateDiscount::make([
                    'model_type' => $modelType,
                    'model_id' => $toModelId,
                    'name' => $discount->name,
                    'discount' => bcmul(
                        $discount->getRawOriginal('discount'),
                        ! $discount->is_percentage && $multiplier === -1 ? -1 : 1
                    ),
                    'is_percentage' => $discount->is_percentage,
                ])
                    ->validate()
                    ->execute();
            });
    }
}
