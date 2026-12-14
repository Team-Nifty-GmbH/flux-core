<?php

use FluxErp\Models\Product;
use FluxErp\Models\StockPosting;
use FluxErp\Models\Warehouse;

test('the stock tab of a product stays within the page width', function (): void {
    $product = Product::factory()->create(['is_active' => true]);
    $warehouse = Warehouse::factory()->create(['is_default' => true]);
    StockPosting::factory()->create([
        'warehouse_id' => $warehouse->getKey(),
        'product_id' => $product->getKey(),
        'posting' => 5,
        'remaining_stock' => 5,
        'description' => str_repeat('Wareneingang Lieferschein ', 12),
    ]);

    $page = visit(route('products.id', ['id' => $product->getKey()]))
        ->assertNoSmoke();

    $page->click('[data-tab-name="product.warehouse-list"]');

    waitForCondition($page, <<<'JS'
        () => Array.from(document.querySelectorAll('table')).filter((table) => table.checkVisibility()).length >= 2
    JS);

    $page->assertScript(<<<'JS'
        () => Array.from(document.querySelectorAll('table, button'))
            .filter((element) => element.checkVisibility())
            .every((element) => element.getBoundingClientRect().right <= window.innerWidth)
    JS)
        ->assertNoJavascriptErrors();
});
