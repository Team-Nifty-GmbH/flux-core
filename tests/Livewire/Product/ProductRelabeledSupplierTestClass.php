<?php

namespace FluxErp\Tests\Livewire\Product;

use FluxErp\Livewire\Product\Product;

class ProductRelabeledSupplierTestClass extends Product
{
    public function supplierFields(): array
    {
        return array_merge(
            parent::supplierFields(),
            ['note' => ['label' => 'Remark for the buyer']]
        );
    }
}
