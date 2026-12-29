<?php

namespace FluxErp\Livewire\Forms;

use FluxErp\Actions\OrderPosition\CreateOrderPosition;
use FluxErp\Actions\OrderPosition\DeleteOrderPosition;
use FluxErp\Actions\OrderPosition\UpdateOrderPosition;
use FluxErp\Models\Product;
use FluxErp\Models\Warehouse;
use FluxErp\Support\Calculation\Rounding;
use FluxErp\Support\Livewire\Attributes\ExcludeFromActionData;
use Livewire\Attributes\Locked;

class OrderPositionForm extends FluxForm
{
    public ?string $alternative_tag = null;

    public null|float|string $amount = 1;

    public ?string $amount_bundle = null;

    public ?string $amount_packed_products = null;

    public ?int $tenant_id = null;

    public ?array $configuration = null;

    public ?int $contact_id = null;

    public ?int $credit_account_id = null;

    public null|string|float $credit_amount = null;

    public ?string $customer_delivery_date = null;

    public ?string $description = null;

    public ?string $discount_flat = null;

    public bool $discount_is_percentage = true;

    public ?string $discount_percentage = null;

    public ?string $ean_code = null;

    #[Locked]
    public ?int $id = null;

    public ?string $indentation = null;

    public ?bool $is_alternative = false;

    public bool $is_bundle_parent = false;

    public bool $is_bundle_position = false;

    #[ExcludeFromActionData]
    public bool $is_configurable = false;

    public bool $is_free_text = false;

    public bool $is_lot_tracked = false;

    public bool $is_net = true;

    public ?int $ledger_account_id = null;

    public ?int $lot_id = null;

    public ?string $margin = null;

    public ?string $name = null;

    public ?int $order_id = null;

    public ?int $origin_position_id = null;

    public ?int $parent_id = null;

    public ?string $possible_delivery_date = null;

    public ?string $system_delivery_date = null;

    public ?string $system_delivery_date_end = null;

    public ?int $post_on_credit_account = null;

    public ?int $price_id = null;

    public ?int $price_list_id = null;

    public ?int $product_id = null;

    public ?string $product_number = null;

    public ?string $provision = null;

    public null|string|float $purchase_price = 0;

    // Virtual attributes
    public ?string $slug_position = null;

    public ?int $sort_number = null;

    public ?int $storage_area_id = null;

    public null|string|float $total_base_gross_price = null;

    public null|string|float $total_base_net_price = null;

    public null|string|float $total_gross_price = null;

    public null|string|float $total_net_price = null;

    public null|float|string $unit_amount = null;

    public ?string $unit_gram_weight = null;

    public null|string|float $unit_gross_price = null;

    public null|string|float $unit_net_price = null;

    public ?int $unit_id = null;

    public null|string|float $unit_price = null;

    public ?array $packaging = null;

    public null|string|float $vat_price = null;

    public ?int $vat_rate_id = null;

    public ?float $vat_rate_percentage = null;

    public ?int $warehouse_id = null;

    protected Product $product;

    public function fill($values): void
    {
        parent::fill($values);

        $basePrice = bcmul($this->unit_price ?? 0, $this->amount ?? 1);

        $this->discount_flat = ! is_null($this->discount_percentage) && bccomp($basePrice, 0) === 1
            ? Rounding::round(bcmul($basePrice, $this->discount_percentage), 2)
            : null;

        $this->discount_percentage = ! is_null($this->discount_percentage)
            ? bcmul($this->discount_percentage, 100)
            : null;
    }

    public function fillFromProduct(?Product $product = null): void
    {
        if ($product instanceof Product) {
            $this->product_id = $product->id;
        }

        $product ??= resolve_static(Product::class, 'query')
            ->whereKey($this->product_id)
            ->first();

        if (! $product) {
            return;
        }

        $this->product = $product;

        $this->vat_rate_id ??= $this->product->vat_rate_id;
        $this->name = $this->product->name;
        $this->product_number = $this->product->product_number;
        $this->ean_code = $this->product->ean;
        $this->unit_gram_weight = $this->product->weight_gram;
        $this->purchase_price = $this->product->purchasePrice();

        $this->warehouse_id ??= resolve_static(Warehouse::class, 'default')?->getKey();

        if (! strip_tags($this->description ?? '')) {
            $this->description = $this->product->description;
        }
    }

    public function applyUnitAmount(): void
    {
        $unitId = data_get($this->packaging, 'unit_id');

        if (! $unitId || ! is_numeric($this->unit_amount)) {
            $this->unit_amount = null;
            $this->unit_id = null;

            return;
        }

        $this->unit_id = $unitId;
        $this->amount = $this->trimDecimals(
            bcmul($this->unit_amount, data_get($this->packaging, 'factor'))
        );
    }

    public function deriveUnitAmount(): void
    {
        $unitId = data_get($this->packaging, 'unit_id');
        $factor = data_get($this->packaging, 'factor');

        if (! $unitId || ! $factor || ! is_numeric($this->amount) || $this->unit_id !== $unitId) {
            $this->unit_amount = null;
            $this->unit_id = null;

            return;
        }

        $unitAmount = $this->trimDecimals(bcdiv($this->amount, $factor));

        // Only a packaging amount that multiplies back to the exact article amount may
        // stand. Anything else would silently move the amount on the next save, and the
        // position would keep claiming a packaging its quantity no longer matches.
        if (bccomp($this->trimDecimals(bcmul($unitAmount, $factor)), $this->amount) !== 0) {
            $this->unit_amount = null;
            $this->unit_id = null;

            return;
        }

        $this->unit_amount = $unitAmount;
    }

    public function getProduct(): Product
    {
        return $this->product;
    }

    public function toActionData(): array
    {
        $data = parent::toActionData();

        if ($this->discount_is_percentage) {
            $data['discount_percentage'] = ! is_null($this->discount_percentage)
                ? bcdiv($this->discount_percentage, 100)
                : null;
        } else {
            $basePrice = $this->total_base_net_price
                ?? bcmul($this->unit_price ?? 0, $this->amount ?? 1);

            if (! is_null($this->discount_flat) && bccomp($basePrice, 0)) {
                $discountPercentage = bcabs(bcdiv($this->discount_flat, $basePrice));
                $data['discount_percentage'] = bccomp($discountPercentage, 1) === 1 ? 1 : $discountPercentage;
            } else {
                $data['discount_percentage'] = null;
            }
        }

        unset(
            $data['discount_flat'],
            $data['discount_is_percentage'],
            $data['is_bundle_parent'],
            $data['packaging'],
            $data['unit_amount']
        );

        return $data;
    }

    protected function trimDecimals(string $value): string
    {
        return str_contains($value, '.')
            ? rtrim(rtrim($value, '0'), '.')
            : $value;
    }

    protected function getActions(): array
    {
        return [
            'create' => CreateOrderPosition::class,
            'update' => UpdateOrderPosition::class,
            'delete' => DeleteOrderPosition::class,
        ];
    }
}
