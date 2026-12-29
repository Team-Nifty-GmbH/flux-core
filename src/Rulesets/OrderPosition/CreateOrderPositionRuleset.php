<?php

namespace FluxErp\Rulesets\OrderPosition;

use FluxErp\Enums\CreditAccountPostingEnum;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\LedgerAccount;
use FluxErp\Models\Lot;
use FluxErp\Models\Order;
use FluxErp\Models\OrderPosition;
use FluxErp\Models\Price;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\StorageArea;
use FluxErp\Models\Tenant;
use FluxErp\Models\Unit;
use FluxErp\Models\VatRate;
use FluxErp\Models\Warehouse;
use FluxErp\Rules\ExistsWithForeign;
use FluxErp\Rules\ModelExists;
use FluxErp\Rules\Numeric;
use FluxErp\Rulesets\FluxRuleset;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;

class CreateOrderPositionRuleset extends FluxRuleset
{
    protected static ?string $model = OrderPosition::class;

    public static function getRules(): array
    {
        return array_merge(
            parent::getRules(),
            resolve_static(DiscountRuleset::class, 'getRules'),
            resolve_static(TagRuleset::class, 'getRules')
        );
    }

    public function rules(): array
    {
        return [
            'uuid' => 'nullable|string|uuid|unique:order_positions,uuid',
            'created_from_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => OrderPosition::class]),
            ],
            'credit_account_id' => [
                'exclude_if:is_free_text,true',
                'exclude_if:is_bundle_position,true',
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => ContactBankConnection::class]),
            ],
            'ledger_account_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => LedgerAccount::class]),
            ],
            'lot_id' => [
                'exclude_if:is_free_text,true',
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Lot::class]),
                app(ExistsWithForeign::class, [
                    'foreignAttribute' => 'product_id',
                    'table' => 'lots',
                ]),
            ],
            'order_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Order::class]),
            ],
            'origin_position_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => OrderPosition::class]),
            ],
            'parent_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => OrderPosition::class]),
            ],
            'price_id' => [
                'exclude_if:is_free_text,true',
                'exclude_if:is_bundle_position,true',
                'exclude_without:product_id',
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Price::class]),
            ],
            'price_list_id' => [
                'exclude_if:is_free_text,true',
                'exclude_if:is_bundle_position,true',
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => PriceList::class]),
            ],
            'product_id' => [
                Rule::when(
                    fn (Fluent $data) => $data->is_free_text === true
                        && $data->get('is_bundle_position', false) === false,
                    'exclude'
                ),
                'integer',
                'nullable',
                Rule::when(
                    fn (Fluent $data): bool => $this->isCarriedOverFromParentOrder($data),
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
            'storage_area_id' => [
                'exclude_if:is_free_text,true',
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => StorageArea::class]),
                app(ExistsWithForeign::class, [
                    'foreignAttribute' => 'warehouse_id',
                    'table' => 'storage_areas',
                ]),
            ],
            'supplier_contact_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Contact::class]),
            ],
            'tenant_id' => [
                'required_without:order_id',
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => Tenant::class]),
            ],
            'unit_id' => [
                'exclude_if:is_free_text,true',
                'exclude_without:product_id',
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Unit::class]),
            ],
            'vat_rate_id' => [
                'exclude_if:is_free_text,true',
                'exclude_if:is_bundle_position,true',
                Rule::when(
                    fn (Fluent $data) => (! $data->is_free_text
                        && ! $data->is_bundle_position)
                        && ! resolve_static(Product::class, 'query')
                            ->whereKey($data->product_id)
                            ->exists(),
                    'required'
                ),
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => VatRate::class]),
            ],
            'warehouse_id' => [
                'exclude_if:is_free_text,true',
                'exclude_without:product_id',
                'required_with:product_id',
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Warehouse::class]),
            ],

            'amount' => [
                'exclude_if:is_free_text,true',
                app(Numeric::class),
                'nullable',
            ],
            'amount_bundle' => [
                app(Numeric::class),
                'nullable',
            ],
            'discount_percentage' => [
                app(Numeric::class, ['min' => 0, 'max' => 1]),
                'nullable',
            ],
            'margin' => [
                'exclude_if:is_free_text,true',
                app(Numeric::class),
                'nullable',
            ],
            'provision' => [
                app(Numeric::class),
                'nullable',
            ],
            'purchase_price' => [
                app(Numeric::class),
                'nullable',
                'exclude_if:is_free_text,true',
            ],
            'unit_price' => [
                'exclude_if:is_free_text,true',
                'exclude_if:is_bundle_position,true',
                'required_without_all:product_id,price_list_id,price_id',
                app(Numeric::class),
                'nullable',
            ],

            'amount_packed_products' => [
                app(Numeric::class),
                'nullable',
            ],
            'customer_delivery_date' => 'date|nullable',
            'ean_code' => 'string|max:255|nullable',
            'possible_delivery_date' => 'date|nullable',
            'system_delivery_date' => 'date|nullable|required_with:system_delivery_date_end',
            'system_delivery_date_end' => 'date|nullable|after_or_equal:system_delivery_date',
            'unit_gram_weight' => [
                app(Numeric::class),
                'nullable',
            ],

            'description' => 'string|nullable',
            'name' => 'required_without:product_id|string|max:255',
            'product_number' => [
                'exclude_if:is_free_text,true',
                'exclude_with:product_id',
                'nullable',
                'string',
                'max:255',
            ],

            'credit_amount' => [
                'exclude_if:is_free_text,true',
                'exclude_if:is_bundle_position,true',
                'exclude_without:credit_account_id',
                'exclude_if:credit_account_id,null',
                'required_with:credit_account_id',
                app(Numeric::class),
            ],
            'post_on_credit_account' => [
                'exclude_if:is_free_text,true',
                'exclude_if:is_bundle_position,true',
                'exclude_without:credit_account_id',
                'exclude_if:credit_account_id,null',
                'required_with:credit_account_id',
                'integer',
                Rule::enum(CreditAccountPostingEnum::class),
                'nullable',
            ],

            'sort_number' => 'nullable|integer|min:0',

            'is_alternative' => 'boolean',
            'is_bundle_position' => 'exclude_without:parent_id|boolean',
            'is_free_text' => 'boolean',
            'is_net' => [
                'exclude_if:is_free_text,true',
                'exclude_if:is_bundle_position,true',
                'required_if:is_free_text,false',
                'required_if:is_bundle_position,false',
                'boolean',
            ],

            'recalculate_order' => 'boolean',
        ];
    }

    protected function isCarriedOverFromParentOrder(Fluent $data): bool
    {
        if (! $data->get('created_from_id') || ! $data->get('product_id') || ! $data->get('order_id')) {
            return false;
        }

        $parentOrderId = resolve_static(Order::class, 'query')
            ->whereKey($data->get('order_id'))
            ->whereRelation(
                'orderType',
                fn (Builder $query) => $query->whereIn(
                    'order_type_enum',
                    [OrderTypeEnum::Refund, OrderTypeEnum::Retoure, OrderTypeEnum::SplitOrder]
                )
            )
            ->value('parent_id');

        return $parentOrderId
            && resolve_static(OrderPosition::class, 'query')
                ->whereKey($data->get('created_from_id'))
                ->where('order_id', $parentOrderId)
                ->where('product_id', $data->get('product_id'))
                ->exists();
    }
}
