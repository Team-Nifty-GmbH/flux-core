<?php

use FluxErp\Models\Language;
use FluxErp\Models\Price;
use FluxErp\Models\PriceList;
use FluxErp\Models\Product;
use FluxErp\Models\ProductCrossSelling;
use FluxErp\Models\VatRate;

beforeEach(function (): void {
    $this->defaultLanguage = Language::factory()->create(['name' => 'Language A', 'is_default' => true]);
    $this->otherLanguage = Language::factory()->create(['name' => 'Language B', 'is_default' => false]);

    PriceList::query()->delete();
    $this->priceList = PriceList::factory()->create([
        'parent_id' => null,
        'is_default' => true,
        'is_net' => true,
    ]);

    $this->product = Product::factory()
        ->for(VatRate::factory()->create(['is_default' => true, 'rate_percentage' => 0.07]))
        ->create([
            'name' => 'Original Name',
            'is_bundle' => false,
            'is_service' => false,
        ]);
    $this->product->tenants()->attach($this->dbTenant->getKey());

    Price::factory()->create([
        'product_id' => $this->product->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'price' => 10,
    ]);

    $this->storedPrice = fn (): float => (float) $this->product
        ->prices()
        ->where('price_list_id', $this->priceList->getKey())
        ->value('price');

    $this->openTab = function ($page, string $tab, string $readySelector) {
        $page->script("() => document.querySelector('[data-tab-name=\"{$tab}\"]').click()");

        return waitForCondition($page, "() => document.querySelector('{$readySelector}')?.offsetParent");
    };

    $this->waitForNetPrice = fn ($page, float $price) => waitForCondition(
        $page,
        "() => Number(document.querySelector('.net-price').value) === {$price}"
    );

    $this->waitUntilSaved = fn ($page) => waitForCondition(
        $page,
        '() => ! [...document.querySelectorAll("button")]
            .some((button) => button.offsetParent && button.textContent.trim() === "Save")'
    );

    $this->visitProduct = function (Product $product) {
        $page = visit(route('products.id', ['id' => $product->getKey()]))->assertNoSmoke();
        $page->script(<<<'JS'
            () => {
                const originalFetch = window.fetch;
                window.openRequests = 0;
                window.lastRequestAt = 0;
                window.fetch = (...args) => {
                    window.openRequests++;

                    return originalFetch(...args).finally(() => {
                        window.openRequests--;
                        window.lastRequestAt = Date.now();
                    });
                };
            }
        JS);

        return $page;
    };

    // no request is open and the last response had time to reach the page
    $this->waitForIdle = fn ($page) => waitForCondition(
        $page,
        '() => window.openRequests === 0 && window.lastRequestAt > 0 && Date.now() - window.lastRequestAt > 300',
        15000
    );

    $this->typeNetPrice = function ($page, string $price) {
        ($this->waitForNetPrice)($page, 10);

        return $page->clear('.net-price >> nth=0')->type('.net-price >> nth=0', $price);
    };
});

test('a changed price survives switching to another tab and back', function (): void {
    $page = ($this->visitProduct)($this->product);
    $page->click('Edit');

    ($this->openTab)($page, 'product.prices', '.net-price');
    ($this->typeNetPrice)($page, '25');
    ($this->openTab)($page, 'product.general', '[wire\\\\:model="product.name"]');
    $page->clear('[wire\:model="product.name"]')->type('[wire\:model="product.name"]', 'Changed Name');
    ($this->openTab)($page, 'product.prices', '.net-price');
    ($this->waitForIdle)($page);
    ($this->waitForNetPrice)($page, 25);

    $page->click('Save');
    ($this->waitUntilSaved)($page);

    expect(($this->storedPrice)())->toBe(25.0)
        ->and($this->product->refresh()->name)->toBe('Changed Name');
});

test('a changed price is saved from another tab', function (): void {
    $page = ($this->visitProduct)($this->product);
    $page->click('Edit');

    ($this->openTab)($page, 'product.prices', '.net-price');
    ($this->typeNetPrice)($page, '25');
    ($this->openTab)($page, 'product.general', '[wire\\\\:model="product.name"]');
    $page->click('Save');
    ($this->waitUntilSaved)($page);

    expect(($this->storedPrice)())->toBe(25.0);
});

test('canceling drops a changed price on every tab', function (string $cancelOn): void {
    $page = ($this->visitProduct)($this->product);
    $page->click('Edit');

    ($this->openTab)($page, 'product.prices', '.net-price');
    ($this->typeNetPrice)($page, '25');

    if ($cancelOn === 'product.general') {
        ($this->openTab)($page, 'product.general', '[wire\\\\:model="product.name"]');
    }

    $page->click('Cancel');
    ($this->waitForIdle)($page);
    $page->click('Edit');

    if ($cancelOn === 'product.general') {
        ($this->openTab)($page, 'product.prices', '.net-price');
    }

    ($this->waitForNetPrice)($page, 10);
    $page->click('Save');
    ($this->waitUntilSaved)($page);

    expect(($this->storedPrice)())->toBe(10.0);
})->with(['product.general', 'product.prices']);

test('a changed cross selling survives switching to another tab and back', function (): void {
    $crossSelling = ProductCrossSelling::factory()->create([
        'product_id' => $this->product->getKey(),
        'name' => 'Accessories',
        'is_active' => true,
    ]);
    $crossSelling->products()->attach(Product::factory()->create()->getKey());

    $page = ($this->visitProduct)($this->product);
    $page->click('Edit');

    $input = '[x-model="productCrossSelling.name"]';
    ($this->openTab)($page, 'product.cross-selling', $input);
    $page->clear($input)->type($input, 'Spare parts');
    ($this->openTab)($page, 'product.general', '[wire\\\\:model="product.name"]');
    ($this->openTab)($page, 'product.cross-selling', $input);
    ($this->waitForIdle)($page);
    waitForCondition($page, "() => document.querySelector('{$input}').value === 'Spare parts'");

    $page->click('Save');
    ($this->waitUntilSaved)($page);

    expect($this->product->productCrossSellings()->pluck('name')->all())->toBe(['Spare parts']);
});

test('a saved or discarded state is loaded again on the prices tab', function (): void {
    $page = ($this->visitProduct)($this->product);
    ($this->openTab)($page, 'product.prices', '.net-price');
    $page->click('Edit');
    ($this->typeNetPrice)($page, '25');

    $page->click('Save');
    ($this->waitUntilSaved)($page);
    $this->product->prices()->update(['price' => 30]);

    ($this->openTab)($page, 'product.general', '[wire\\\\:model="product.name"]');
    ($this->openTab)($page, 'product.prices', '.net-price');
    ($this->waitForNetPrice)($page, 30);

    $page->click('Edit')
        ->clear('.net-price >> nth=0')
        ->type('.net-price >> nth=0', '40');
    $page->script("() => Livewire.all().find((component) => component.name.endsWith('product.product')).\$wire.localize()");
    ($this->waitForNetPrice)($page, 30);

    $page->assertNoJavascriptErrors();
});

test('dropping an override restores the calculated price after switching tabs', function (): void {
    PriceList::factory()->create([
        'parent_id' => $this->priceList->getKey(),
        'name' => 'Child List',
        'is_default' => false,
        'is_purchase' => false,
        'is_net' => true,
    ]);
    $childInput = '[...document.querySelectorAll(".net-price")][1]';
    $toggle = '[...document.querySelectorAll("[x-model\\\\.boolean=\\"priceList.is_editable\\"]")][1]';

    $page = ($this->visitProduct)($this->product);
    $page->click('Edit');
    ($this->openTab)($page, 'product.prices', '.net-price');
    waitForCondition($page, "() => Number({$childInput}.value) === 10");

    $page->script("() => {$toggle}.click()");
    $page->clear('.net-price >> nth=1')->type('.net-price >> nth=1', '25');
    ($this->openTab)($page, 'product.general', '[wire\\\\:model="product.name"]');
    ($this->openTab)($page, 'product.prices', '.net-price');
    waitForCondition($page, "() => Number({$childInput}.value) === 25");

    $page->script("() => {$toggle}.click()");
    waitForCondition($page, "() => Number({$childInput}.value) === 10");
});

test('resetting a variant price loads the inherited price', function (): void {
    $variant = Product::factory()->create([
        'parent_id' => $this->product->getKey(),
        'vat_rate_id' => $this->product->vat_rate_id,
        'is_bundle' => false,
        'is_service' => false,
    ]);
    $variant->tenants()->attach($this->dbTenant->getKey());
    Price::factory()->create([
        'product_id' => $variant->getKey(),
        'price_list_id' => $this->priceList->getKey(),
        'price' => 20,
        'is_inherited' => false,
    ]);

    $page = ($this->visitProduct)($variant);
    ($this->openTab)($page, 'product.prices', '.net-price');
    ($this->waitForNetPrice)($page, 20);

    $page->script('() => document.querySelector("[title=\\"Reset to inherited\\"]").click()');
    ($this->waitForNetPrice)($page, 10);
});
