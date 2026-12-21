<?php

use FluxErp\Models\Language;
use FluxErp\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

test('getTranslatableAttributes returns array', function (): void {
    $product = Product::factory()->create();

    $translatable = $product->getTranslatableAttributes();

    expect($translatable)->toBeArray()->toContain('name', 'description');
});

test('model can be localized', function (): void {
    $product = Product::factory()->create(['name' => 'English Name']);

    // Store a translation
    $product->attributeTranslations()->create([
        'language_id' => $this->defaultLanguage->getKey(),
        'attribute' => 'name',
        'value' => 'Translated Name',
    ]);

    $product->localize($this->defaultLanguage->getKey());

    expect($product->name)->toBe('Translated Name');
});

test('retrieved hook localizes model based on app locale when session is empty', function (): void {
    $language = Language::query()->where('language_code', 'fr')->first()
        ?? Language::factory()->create(['language_code' => 'fr']);

    $product = Product::factory()->create(['name' => 'English Name']);

    $product->attributeTranslations()->create([
        'language_id' => $language->getKey(),
        'attribute' => 'name',
        'value' => 'Nom Français',
    ]);

    // No session set, but app locale is set to the language code
    app()->setLocale('fr');

    $freshProduct = Product::query()->find($product->getKey());

    expect($freshProduct->name)->toBe('Nom Français');
});

test('localize falls back to app locale when no language id given and session is empty', function (): void {
    $language = Language::query()->where('language_code', 'de')->first()
        ?? Language::factory()->create(['language_code' => 'de']);

    $product = Product::factory()->create(['name' => 'English Name']);

    $product->attributeTranslations()->create([
        'language_id' => $language->getKey(),
        'attribute' => 'name',
        'value' => 'Deutscher Name',
    ]);

    app()->setLocale('de');

    $product->localize();

    expect($product->name)->toBe('Deutscher Name');
});

test('clearing a translatable attribute in a non default language keeps the base value', function (): void {
    $language = Language::factory()->create();
    $product = Product::factory()->create(['description' => 'Base description']);

    $product->attributeTranslations()->create([
        'language_id' => $language->getKey(),
        'attribute' => 'description',
        'value' => 'Translated description',
    ]);

    Session::put('selectedLanguageId', $language->getKey());

    $localized = Product::query()->whereKey($product->getKey())->first();
    expect($localized->description)->toBe('Translated description');

    $localized->description = null;
    $localized->save();

    expect(DB::table('products')->where('id', $product->getKey())->value('description'))
        ->toBe('Base description')
        ->and(
            $product->attributeTranslations()
                ->where('language_id', $language->getKey())
                ->where('attribute', 'description')
                ->exists()
        )
        ->toBeFalse();
});

test('translations of a model list are loaded in a single query', function (): void {
    $language = Language::factory()->create();
    $products = Product::factory()->count(5)->create();

    foreach ($products as $product) {
        $product->attributeTranslations()->create([
            'language_id' => $language->getKey(),
            'attribute' => 'name',
            'value' => 'Translated ' . $product->getKey(),
        ]);
    }

    Session::put('selectedLanguageId', $language->getKey());

    DB::enableQueryLog();
    $loaded = Product::query()->whereKey($products->modelKeys())->get();
    $translationQueries = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains($query['query'], 'attribute_translations'))
        ->count();
    DB::disableQueryLog();

    expect($translationQueries)->toBe(1)
        ->and($loaded->pluck('name')->sort()->values()->all())
        ->toBe($products->map(fn (Product $product): string => 'Translated ' . $product->getKey())->sort()->values()->all());
});

test('a locale without language is looked up only once per list', function (): void {
    Product::factory()->count(5)->create();

    app()->setLocale('xx');

    DB::enableQueryLog();
    Product::query()->get();
    $languageQueries = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains($query['query'], 'from `languages`'))
        ->count();
    DB::disableQueryLog();

    expect($languageQueries)->toBe(1);
});

test('creating a language for a cached missing locale is picked up', function (): void {
    $product = Product::factory()->create(['name' => 'Base name']);

    app()->setLocale('xx');
    Product::query()->whereKey($product->getKey())->first();

    $language = Language::factory()->create(['language_code' => 'xx']);
    $product->attributeTranslations()->create([
        'language_id' => $language->getKey(),
        'attribute' => 'name',
        'value' => 'Translated name',
    ]);

    expect(Product::query()->whereKey($product->getKey())->first()->name)->toBe('Translated name');
});

test('saving a partially selected model in a non default language keeps unselected columns', function (): void {
    $language = Language::factory()->create();
    $product = Product::factory()->create(['description' => 'Base description']);

    $product->attributeTranslations()->create([
        'language_id' => $language->getKey(),
        'attribute' => 'description',
        'value' => 'Translated description',
    ]);

    Session::put('selectedLanguageId', $language->getKey());

    $partial = Product::query()->whereKey($product->getKey())->first(['id', 'name']);
    $partial->name = 'Translated name';
    $partial->save();

    expect(DB::table('products')->where('id', $product->getKey())->value('description'))
        ->toBe('Base description')
        ->and($product->getAttributeTranslation('description', $language->getKey()))
        ->toBe('Translated description');
});

test('saving another field in a non default language keeps existing translations', function (): void {
    $language = Language::factory()->create();
    $product = Product::factory()->create(['name' => 'Base name']);

    $product->attributeTranslations()->create([
        'language_id' => $language->getKey(),
        'attribute' => 'name',
        'value' => 'Translated name',
    ]);

    Session::put('selectedLanguageId', $language->getKey());

    $localized = Product::query()->whereKey($product->getKey())->first();
    $localized->ean = '4006381333931';
    $localized->save();

    expect(DB::table('products')->where('id', $product->getKey())->value('name'))
        ->toBe('Base name')
        ->and($product->getAttributeTranslation('name', $language->getKey()))
        ->toBe('Translated name');
});

test('models read with a cursor are localized', function (): void {
    $language = Language::factory()->create();
    $product = Product::factory()->create(['name' => 'Base name']);

    $product->attributeTranslations()->create([
        'language_id' => $language->getKey(),
        'attribute' => 'name',
        'value' => 'Translated name',
    ]);

    Session::put('selectedLanguageId', $language->getKey());

    expect(Product::query()->whereKey($product->getKey())->cursor()->first()->name)
        ->toBe('Translated name');
});

test('saving a model that was never localized keeps existing translations', function (): void {
    $language = Language::factory()->create();
    $product = Product::factory()->create(['name' => 'Base name']);

    $product->attributeTranslations()->create([
        'language_id' => $language->getKey(),
        'attribute' => 'name',
        'value' => 'Translated name',
    ]);

    Session::put('selectedLanguageId', $language->getKey());

    $unlocalized = app(Product::class)->newFromBuilder(
        (array) DB::table('products')->where('id', $product->getKey())->first()
    );
    $unlocalized->ean = '4006381333931';
    $unlocalized->save();

    expect($product->getAttributeTranslation('name', $language->getKey()))->toBe('Translated name');
});
