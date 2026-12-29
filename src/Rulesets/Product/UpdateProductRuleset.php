<?php

namespace FluxErp\Rulesets\Product;

use FluxErp\Enums\BundleTypeEnum;
use FluxErp\Enums\LedgerAccountTypeEnum;
use FluxErp\Enums\StockRemovalStrategyEnum;
use FluxErp\Enums\TimeUnitEnum;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Media;
use FluxErp\Models\Product;
use FluxErp\Models\ProductCrossSelling;
use FluxErp\Models\Unit;
use FluxErp\Models\VatRate;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;
use FluxErp\Rulesets\ProductCrossSelling\CreateProductCrossSellingRuleset;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class UpdateProductRuleset extends FluxRuleset
{
    protected static ?string $model = Product::class;

    public static function getRules(): array
    {
        return array_merge(
            parent::getRules(),
            resolve_static(TenantRuleset::class, 'getRules'),
            resolve_static(ProductOptionRuleset::class, 'getRules'),
            resolve_static(ProductPropertyRuleset::class, 'getRules'),
            resolve_static(PriceRuleset::class, 'getRules'),
            resolve_static(BundleProductRuleset::class, 'getRules'),
            resolve_static(SupplierRuleset::class, 'getRules'),
            resolve_static(CategoryRuleset::class, 'getRules'),
            resolve_static(TagRuleset::class, 'getRules'),
            Arr::prependKeysWith(
                array_merge(
                    Arr::except(
                        resolve_static(CreateProductCrossSellingRuleset::class, 'getRules'),
                        ['product_id']
                    ),
                    [
                        'id' => [
                            'sometimes',
                            'required',
                            'integer',
                            app(ModelExists::class, ['model' => ProductCrossSelling::class]),
                        ],
                    ]
                ),
                'product_cross_sellings.*.'
            )
        );
    }

    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Product::class]),
            ],
            'cover_media_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Media::class, 'subject' => Product::class]),
            ],
            'ledger_account_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => LedgerAccount::class, 'subject' => Product::class])
                    ->where('ledger_account_type_enum', LedgerAccountTypeEnum::Revenue),
            ],
            'parent_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Product::class, 'subject' => Product::class])
                    ->whereNull('parent_id'),
            ],
            'vat_rate_id' => [
                'sometimes',
                'required',
                'integer',
                app(ModelExists::class, ['model' => VatRate::class, 'subject' => Product::class])
                    ->where('is_sales', true),
            ],
            'unit_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Unit::class, 'subject' => Product::class]),
            ],
            'purchase_unit_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Unit::class, 'subject' => Product::class]),
            ],
            'reference_unit_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Unit::class, 'subject' => Product::class]),
            ],

            'bundle_type_enum' => [
                'required_if_accepted:is_bundle',
                'nullable',
                Rule::enum(BundleTypeEnum::class),
            ],

            'product_number' => [
                'string',
                'nullable',
            ],
            'name' => 'string|max:255',
            'description' => 'string|nullable',
            'weight_gram' => 'numeric|nullable',
            'dimension_length_mm' => 'numeric|nullable',
            'dimension_width_mm' => 'numeric|nullable',
            'dimension_height_mm' => 'numeric|nullable',
            'selling_unit' => 'numeric|nullable',
            'basic_unit' => 'numeric|nullable',
            'time_unit_enum' => [
                'nullable',
                'required_if:is_service,true',
                Rule::enum(TimeUnitEnum::class),
            ],
            'stock_removal_strategy_enum' => [
                'nullable',
                Rule::enum(StockRemovalStrategyEnum::class),
            ],
            'ean' => 'string|nullable',
            'customs_tariff_number' => 'string|nullable|max:64',
            'min_delivery_time' => 'integer|nullable',
            'max_delivery_time' => 'integer|nullable',
            'restock_time' => 'integer|nullable',
            'min_shelf_life_days' => 'nullable|integer|min:0',
            'purchase_steps' => 'numeric|nullable',
            'packaging_ean' => 'string|max:255|nullable',
            'min_purchase' => 'numeric|nullable',
            'max_purchase' => 'numeric|nullable',
            'seo_keywords' => 'string|nullable',
            'search_aliases' => [
                'array',
                'nullable',
            ],
            'search_aliases.*' => 'string|max:255|distinct',
            'posting_account' => 'string|max:255|nullable',
            'warning_stock_amount' => 'numeric|nullable',

            'is_active' => 'boolean',
            'is_highlight' => 'boolean',
            'is_lot_tracked' => 'boolean',
            'is_bundle' => [
                'required_with:bundle_type_enum',
                'required_if:bundle_type_enum,null',
                'boolean',
            ],
            'is_configurable' => 'boolean',
            'is_service' => 'boolean',
            'is_shipping_free' => 'boolean',
            'is_shipping_item' => 'boolean',
            'is_variant_parent' => 'boolean',
            'has_serial_numbers' => 'boolean',
            'is_nos' => 'boolean',
            'is_active_export_to_web_shop' => 'boolean',
        ];
    }
}
