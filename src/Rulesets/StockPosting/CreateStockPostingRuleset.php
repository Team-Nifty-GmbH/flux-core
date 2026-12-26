<?php

namespace FluxErp\Rulesets\StockPosting;

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Lot;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\Product;
use FluxErp\Models\SerialNumber;
use FluxErp\Models\StockPosting;
use FluxErp\Models\StorageArea;
use FluxErp\Models\Warehouse;
use FluxErp\Rules\ExistsWithForeign;
use FluxErp\Rules\ModelExists;
use FluxErp\Rules\Numeric;
use FluxErp\Rulesets\FluxRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;

class CreateStockPostingRuleset extends FluxRuleset
{
    protected static ?string $model = StockPosting::class;

    public static function getRules(): array
    {
        return array_merge(
            parent::getRules(),
            resolve_static(SerialNumberRuleset::class, 'getRules'),
            resolve_static(AddressRuleset::class, 'getRules')
        );
    }

    public function rules(): array
    {
        return [
            'uuid' => 'nullable|string|uuid|unique:stock_postings,uuid',
            'lot_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => Lot::class]),
                app(ExistsWithForeign::class, [
                    'foreignAttribute' => 'product_id',
                    'table' => 'lots',
                ]),
            ],
            'order_position_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => OrderPosition::class]),
            ],
            'parent_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => StockPosting::class]),
            ],
            'product_id' => [
                'required',
                'integer',
                Rule::when(
                    fn (Fluent $data): bool => $this->belongsToCarriedOverPosition($data),
                    [
                        app(ModelExists::class, ['model' => Product::class]),
                    ],
                    [
                        app(ModelExists::class, ['model' => Product::class])
                            ->where('is_variant_parent', false)
                            ->whereDoesntHave(
                                'children',
                                fn (Builder $query) => $query->where('is_active', true)
                            ),
                    ]
                ),
            ],
            'serial_number_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => SerialNumber::class]),
            ],
            'storage_area_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => StorageArea::class]),
                app(ExistsWithForeign::class, [
                    'foreignAttribute' => 'warehouse_id',
                    'table' => 'storage_areas',
                ]),
            ],
            'warehouse_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Warehouse::class]),
            ],
            'purchase_price' => [
                'nullable',
                new Numeric(),
            ],
            'posting' => [
                'required',
                new Numeric(),
            ],
            'description' => 'string|nullable',
        ];
    }

    protected function belongsToCarriedOverPosition(Fluent $data): bool
    {
        return $data->get('order_position_id')
            && $data->get('product_id')
            && resolve_static(OrderPosition::class, 'query')
                ->whereKey($data->get('order_position_id'))
                ->where('product_id', $data->get('product_id'))
                ->whereNotNull('created_from_id')
                ->whereHas(
                    'order',
                    fn (Builder $query) => $query
                        ->whereNotNull('parent_id')
                        ->whereRelation(
                            'orderType',
                            fn (Builder $query) => $query->whereIn(
                                'order_type_enum',
                                [OrderTypeEnum::Retoure, OrderTypeEnum::SplitOrder]
                            )
                        )
                )
                ->exists();
    }
}
