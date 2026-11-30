<?php

use FluxErp\Models\Language;
use FluxErp\Models\Price;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\VatRate;

test('a price save that fails on a field of another tab shows why and stays in edit mode', function (): void {
    Language::factory()->create(['is_default' => true]);
    PriceList::query()->delete();
    $priceList = PriceList::factory()->create([
        'parent_id' => null,
        'is_default' => true,
        'is_net' => true,
    ]);

    $product = Product::factory()
        ->for(VatRate::factory()->create(['is_default' => true, 'rate_percentage' => 0.07]))
        ->create(['is_bundle' => false]);
    $product->tenants()->attach($this->dbTenant->getKey());
    $product->forceFill(['is_service' => true, 'time_unit_enum' => null])->saveQuietly();

    Price::factory()->create([
        'product_id' => $product->getKey(),
        'price_list_id' => $priceList->getKey(),
        'price' => 0.2,
    ]);

    $page = visit(route('products.id', ['id' => $product->getKey()]))
        ->assertNoSmoke();

    $page->click('Prices')
        ->wait(1)
        ->click('Edit')
        ->clear('.net-price >> nth=0')
        ->type('.net-price >> nth=0', '0.35')
        ->click('Save')
        ->wait(1)
        ->assertScript(<<<'JS'
            [...document.querySelectorAll('[x-data^="tallstackui_toastLoop"]')]
                .some((toast) => toast.offsetParent !== null && toast.innerText.includes('is required when'))
        JS)
        ->assertVisible('.net-price:not([readonly]) >> nth=0');

    expect((float) $product->prices()->where('price_list_id', $priceList->getKey())->value('price'))
        ->toBe(0.2);
});
