<?php

namespace FluxErp\Actions\StockPosting;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\StockPosting;
use FluxErp\Models\Warehouse;
use FluxErp\Rulesets\StockPosting\CreateStockPostingsFromOrderRuleset;
use FluxErp\Support\Stock\StockAllocator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateStockPostingsFromOrder extends FluxAction
{
    public static function models(): array
    {
        return [StockPosting::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateStockPostingsFromOrderRuleset::class;
    }

    public function performAction(): bool
    {
        $order = resolve_static(Order::class, 'query')
            ->where('id', $this->data['id'])
            ->with([
                'orderPositions' => fn ($query) => $query->where('is_free_text', false)
                    ->select([
                        'id',
                        'lot_id',
                        'order_id',
                        'origin_position_id',
                        'parent_id',
                        'product_configuration_group_item_id',
                        'product_id',
                        'storage_area_id',
                        'warehouse_id',
                        'amount',
                        'unit_net_price',
                    ]),
                'orderPositions.reservedStock',
                'orderPositions.stockPostings',
                'orderPositions.product:id,name,is_nos,is_lot_tracked,is_service',
                'orderPositions.warehouse:id,name,requires_storage_area',
                'orderType:id,order_type_enum',
            ])
            ->first(['id', 'order_type_id', 'order_number']);

        if (! $order->orderType->order_type_enum->postsStock()) {
            return true;
        }

        $postStock = ! data_get($this->data, 'only_reserve_stock', false);
        $postsStockIn = $order->orderType->order_type_enum->postsStockIn();
        $description = __(Str::headline($order->orderType->order_type_enum->value)) . ' ' . $order->order_number;

        foreach ($order->orderPositions as $orderPosition) {
            if ($orderPosition->product?->is_service) {
                continue;
            }

            if ($order->orderPositions
                ->where('parent_id', $orderPosition->getKey())
                ->whereNotNull('product_configuration_group_item_id')
                ->isNotEmpty()
            ) {
                continue;
            }

            $posting = bcabs($orderPosition->stockPostings()->sum('posting'));

            if (bccomp($posting, $orderPosition->amount) >= 0) {
                continue;
            }

            $orderPosition->warehouse_id ??= resolve_static(Warehouse::class, 'default')?->id;
            $open = bcsub($orderPosition->amount, $posting);

            // Handle Purchase Orders and alike.
            if ($postsStockIn && $postStock) {
                foreach ($this->stockReceipts($orderPosition, $open) as $receipt) {
                    $this->ensureReceiptIsComplete($orderPosition, $receipt);

                    CreateStockPosting::make(array_merge(
                        [
                            'order_position_id' => $orderPosition->id,
                            'product_id' => $orderPosition->product_id,
                            'warehouse_id' => $orderPosition->warehouse_id,
                            'purchase_price' => $orderPosition->unit_net_price,
                            'description' => $description,
                        ],
                        $receipt
                    ))
                        ->checkPermission()
                        ->validate()
                        ->execute();
                }

                continue;
            } elseif ($postsStockIn) {
                continue;
            }

            // Handle Sales Orders and alike.
            $reserved = $orderPosition->reservedStock()->sum('reserved_amount');

            // Check if stock is already reserved.
            if (bccomp($open, $reserved) <= 0) {
                if ($postStock) {
                    $this->postReservedStock($orderPosition, $open, $description);
                }

                continue;
            }

            $allocator = StockAllocator::make(
                productId: $orderPosition->product_id,
                warehouseId: $orderPosition->warehouse_id,
            );

            $availableStock = $allocator->query()->sum('remaining_stock');

            if (bccomp($open, bcadd($availableStock, $reserved)) === 1 && ! $orderPosition->product->is_nos) {
                throw ValidationException::withMessages([
                    'orderPositions' => [
                        __(
                            'Not enough stock available in warehouse :warehouse for product :product.',
                            [
                                'warehouse' => $orderPosition->warehouse?->name,
                                'product' => $orderPosition->product->name,
                            ]
                        ),
                    ],
                ]);
            }

            if ($postStock) {
                // Post reserved stock
                $this->postReservedStock($orderPosition, $open, $description);

                // Post remaining stock
                $open = bcsub($open, $reserved);

                $allocation = $allocator->allocate($open);

                foreach ($allocation as $item) {
                    $stockPosting = data_get($item, 'stockPosting');
                    $posting = data_get($item, 'amount');

                    CreateStockPosting::make([
                        'lot_id' => $stockPosting->lot_id,
                        'order_position_id' => $orderPosition->id,
                        'parent_id' => $stockPosting->id,
                        'product_id' => $orderPosition->product_id,
                        'serial_number_id' => $stockPosting->serial_number_id,
                        'storage_area_id' => $stockPosting->storage_area_id,
                        'warehouse_id' => $orderPosition->warehouse_id,
                        'posting' => bcmul($posting, -1),
                        'purchase_price' => $stockPosting->purchase_price,
                        'description' => $description,
                    ])
                        ->checkPermission()
                        ->validate()
                        ->execute();

                    UpdateStockPosting::make([
                        'id' => $stockPosting->id,
                        'remaining_stock' => bcsub($stockPosting->remaining_stock, $posting),
                    ])
                        ->checkPermission()
                        ->validate()
                        ->execute();

                    $open = bcsub($open, $posting);
                }

                if (bccomp($open, 0) === 1 && $orderPosition->product->is_nos) {
                    CreateStockPosting::make([
                        'order_position_id' => $orderPosition->id,
                        'product_id' => $orderPosition->product_id,
                        'warehouse_id' => $orderPosition->warehouse_id,
                        'posting' => bcmul($open, -1),
                        'description' => $description,
                    ])
                        ->checkPermission()
                        ->validate()
                        ->execute();
                }
            } else {
                $open = bcsub($open, $reserved);

                // Reserve remaining stock
                $allocation = $allocator->allocate($open);

                foreach ($allocation as $item) {
                    $stockPosting = data_get($item, 'stockPosting');
                    $posting = data_get($item, 'amount');

                    $orderPosition->reservedStock()->attach($stockPosting->id, ['reserved_amount' => $posting]);

                    UpdateStockPosting::make([
                        'id' => $stockPosting->id,
                        'remaining_stock' => bcsub($stockPosting->remaining_stock, $posting),
                        'reserved_stock' => bcadd($stockPosting->reserved_stock, $posting),
                    ])
                        ->checkPermission()
                        ->validate()
                        ->execute();

                    $open = bcsub($open, $posting);
                }
            }
        }

        return true;
    }

    protected function ensureReceiptIsComplete(OrderPosition $orderPosition, array $receipt): void
    {
        $errors = [];

        if ($orderPosition->warehouse?->requires_storage_area && ! data_get($receipt, 'storage_area_id')) {
            $errors[] = __(
                'Choose a storage area in warehouse :warehouse for product :product.',
                [
                    'warehouse' => $orderPosition->warehouse->name,
                    'product' => $orderPosition->product->name,
                ]
            );
        }

        if ($orderPosition->product?->is_lot_tracked && ! data_get($receipt, 'lot_id')) {
            $errors[] = __('Choose a lot for product :product.', ['product' => $orderPosition->product->name]);
        }

        if ($errors) {
            throw ValidationException::withMessages(['orderPositions' => $errors]);
        }
    }

    protected function postReservedStock(
        OrderPosition $orderPosition,
        string|int|float $open,
        ?string $description = null): void
    {
        // Used reserved stock for stock posting.
        foreach ($orderPosition->reservedStock as $stockPosting) {
            if (bccomp($open, 0) === 0) {
                UpdateStockPosting::make([
                    'id' => $stockPosting->id,
                    'remaining_stock' => bcadd(
                        $stockPosting->remaining_stock,
                        $stockPosting->pivot->reserved_amount
                    ),
                    'reserved_stock' => bcsub(
                        $stockPosting->reserved_stock,
                        $stockPosting->pivot->reserved_amount
                    ),
                ])
                    ->checkPermission()
                    ->validate()
                    ->execute();

                $orderPosition->reservedStock()->detach();
            }

            if (bccomp($open, $stockPosting->pivot->reserved_amount) === -1) {
                $posting = $open;

                $open = 0;
            } else {
                $posting = $stockPosting->pivot->reserved_amount;

                $open = bcsub($open, $posting);
            }

            CreateStockPosting::make([
                'lot_id' => $stockPosting->lot_id,
                'order_position_id' => $orderPosition->id,
                'product_id' => $orderPosition->product_id,
                'serial_number_id' => $stockPosting->serial_number_id,
                'storage_area_id' => $stockPosting->storage_area_id,
                'warehouse_id' => $orderPosition->warehouse_id,
                'posting' => bcmul($posting, -1),
                'purchase_price' => $stockPosting->purchase_price,
                'description' => $description,
            ])
                ->checkPermission()
                ->validate()
                ->execute();

            UpdateStockPosting::make([
                'id' => $stockPosting->id,
                'remaining_stock' => bccomp($stockPosting->pivot->reserved_amount, $posting) === 1
                    ? bcadd(
                        $stockPosting->remaining_stock,
                        bcsub($stockPosting->pivot->reserved_amount, $posting)
                    )
                    : $stockPosting->remaining_stock,
                'reserved_stock' => bcsub(
                    $stockPosting->reserved_stock,
                    $stockPosting->pivot->reserved_amount
                ),
            ])
                ->checkPermission()
                ->validate()
                ->execute();

            $orderPosition->reservedStock()->detach();
        }
    }

    protected function stockReceipts(OrderPosition $orderPosition, string $open): array
    {
        if (bccomp($open, 0) !== 1) {
            return [];
        }

        if ($orderPosition->lot_id
            || $orderPosition->storage_area_id
            || ! $orderPosition->origin_position_id
        ) {
            return [
                [
                    'lot_id' => $orderPosition->lot_id,
                    'storage_area_id' => $orderPosition->storage_area_id,
                    'posting' => $open,
                ],
            ];
        }

        $receipts = [];
        $withdrawals = resolve_static(StockPosting::class, 'query')
            ->where('order_position_id', $orderPosition->origin_position_id)
            ->where('product_id', $orderPosition->product_id)
            ->where('posting', '<', 0)
            ->orderBy('id')
            ->get(['id', 'lot_id', 'storage_area_id', 'warehouse_id', 'posting', 'purchase_price']);

        foreach ($withdrawals as $withdrawal) {
            if (bccomp($open, 0) !== 1) {
                break;
            }

            $amount = bccomp($open, bcabs($withdrawal->posting)) === 1 ? bcabs($withdrawal->posting) : $open;
            $receipts[] = [
                'lot_id' => $withdrawal->lot_id,
                'storage_area_id' => $withdrawal->warehouse_id === $orderPosition->warehouse_id
                    ? $withdrawal->storage_area_id
                    : null,
                'posting' => $amount,
                'purchase_price' => $withdrawal->purchase_price ?? $orderPosition->unit_net_price,
            ];
            $open = bcsub($open, $amount);
        }

        if (bccomp($open, 0) === 1) {
            $receipts[] = ['posting' => $open];
        }

        return $receipts;
    }
}
