<?php

namespace FluxErp\Livewire\Forms;

use FluxErp\Actions\Product\CreateProduct;
use FluxErp\Actions\Product\DeleteProduct;
use FluxErp\Actions\Product\RestoreProduct;
use FluxErp\Actions\Product\UpdateProduct;
use FluxErp\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Livewire\Attributes\Locked;

class ProductForm extends FluxForm
{
    public ?string $avatar_url = null;

    public ?float $basic_unit = null;

    public array $bundle_products = [];

    public ?string $bundle_type_enum = null;

    public array $categories = [];

    public ?int $children_count = null;

    public ?int $tenant_id = null;

    public array $tenants = [];

    public ?int $cover_media_id = null;

    public ?string $customs_tariff_number = null;

    public ?string $description = null;

    public ?float $dimension_height_mm = null;

    public ?float $dimension_length_mm = null;

    public ?float $dimension_width_mm = null;

    public ?string $ean = null;

    public ?bool $has_serial_numbers = false;

    #[Locked]
    public ?int $id = null;

    public ?bool $is_active = true;

    public ?bool $is_active_export_to_web_shop = false;

    #[Locked]
    public ?bool $is_bundle = false;

    public ?bool $is_configurable = false;

    public ?bool $is_highlight = false;

    public ?bool $is_lot_tracked = false;

    public ?bool $is_nos = false;

    public ?bool $is_service = false;

    public ?bool $is_shipping_free = false;

    public ?bool $is_shipping_item = false;

    public ?int $ledger_account_id = null;

    public ?int $max_delivery_time = null;

    public ?float $max_purchase = null;

    public ?int $min_delivery_time = null;

    public ?float $min_purchase = null;

    public ?int $min_shelf_life_days = null;

    public ?string $name = null;

    public ?string $packaging_ean = null;

    public ?array $parent = null;

    public ?int $parent_id = null;

    public ?string $posting_account = null;

    public array $prices = [];

    public array $product_cross_sellings = [];

    public ?string $product_number = null;

    public array $product_properties = [];

    public ?string $product_type = null;

    public ?float $purchase_steps = null;

    public ?int $purchase_unit_id = null;

    public ?int $reference_unit_id = null;

    public ?int $restock_time = null;

    public ?array $search_aliases = null;

    public ?float $selling_unit = null;

    public ?string $seo_keywords = null;

    public ?int $stock = null;

    public ?string $stock_removal_strategy_enum = null;

    public array $suppliers = [];

    public array $tags = [];

    public ?string $time_unit_enum = null;

    public ?int $unit_id = null;

    public ?array $vat_rate = null;

    public ?int $vat_rate_id = null;

    public ?float $warning_stock_amount = null;

    public ?float $weight_gram = null;

    protected ?Product $cachedProductModel = null;

    public function fill($values): void
    {
        if ($values instanceof Model) {
            $values->loadMissing([
                'bundleProducts:id',
                'ownCategories:id',
                'tenants:id',
                'coverMedia',
                'parent',
                'ownProductProperties:id,product_property_group_id,name,property_type_enum,product_product_property.value',
                'ownProductProperties.productPropertyGroup:id,name',
                'ownSuppliers:id,main_address_id,customer_number',
                'ownSuppliers.mainAddress:id,name',
                'tags:id',
                'vatRate:id,rate_percentage',
            ]);

            $values->setRelation('categories', $values->ownCategories)
                ->setRelation('productProperties', $values->ownProductProperties)
                ->setRelation('suppliers', $values->ownSuppliers)
                ->append('avatar_url');
        }

        parent::fill($values);

        $this->categories = array_column($this->categories, 'id');
        $this->tags = array_column($this->tags, 'id');
        $this->tenants = array_column($this->tenants, 'id');
        $this->parent = $this->parent
            ? [
                'label' => $values->parent->getLabel(),
                'url' => $values->parent->getUrl(),
            ]
            : null;

        $this->bundle_products = array_map(function ($bundleProduct) {
            return [
                'id' => $bundleProduct['id'] ?? null,
                'count' => $bundleProduct['pivot']['count'] ?? 0,
            ];
        }, $this->bundle_products);

        // The supplier fields live on the pivot, the form binds and saves them flat.
        $this->suppliers = array_map(
            fn (array $supplier) => array_merge(Arr::except($supplier, 'pivot'), $supplier['pivot'] ?? []),
            $this->suppliers
        );
    }

    public function getProductModel(): ?Product
    {
        if (! $this->id) {
            return null;
        }

        return $this->cachedProductModel ??= resolve_static(Product::class, 'query')
            ->whereKey($this->id)
            ->first();
    }

    protected function getActions(): array
    {
        return [
            'create' => CreateProduct::class,
            'restore' => RestoreProduct::class,
            'update' => UpdateProduct::class,
            'delete' => DeleteProduct::class,
        ];
    }
}
