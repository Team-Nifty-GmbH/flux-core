<?php

use FluxErp\Models\Language;
use FluxErp\Models\PriceList;
use FluxErp\Models\Tenant;
use FluxErp\Models\VatRate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

test('default returns the default model', function (): void {
    expect(Language::default())->not->toBeNull();
});

test('default returns null when no default exists', function (): void {
    PriceList::query()->update(['is_default' => false]);

    expect(PriceList::default())->toBeNull();
});

test('setting new default unsets previous default', function (): void {
    $first = VatRate::factory()->create(['is_default' => true]);
    $second = VatRate::factory()->create(['is_default' => true]);

    expect($first->fresh()->is_default)->toBeFalse();
    expect($second->fresh()->is_default)->toBeTrue();
});

test('default works with serializable_classes disabled', function (): void {
    // Simulate Laravel 13 default: no class unserialization allowed
    config()->set('cache.serializable_classes', false);
    config()->set('cache.default', 'file');
    Cache::store('file')->flush();
    Cache::forgetDriver('file');

    // First call caches the default as array (not model)
    $language = Language::default();
    expect($language)->not->toBeNull();

    // Flush memo so next call must deserialize from file cache
    Cache::forgetDriver('file');

    // With serializable_classes=false and a cached model object,
    // unserialize() returns __PHP_Incomplete_Class which causes
    // a TypeError on the return type ?static.
    // With the array fix, this works because arrays serialize safely.
    $languageFromCache = Language::default();
    expect($languageFromCache)->not->toBeNull()
        ->and($languageFromCache)->toBeInstanceOf(Language::class)
        ->and($languageFromCache->getKey())->toBe($language->getKey());
});

test('default model does not shadow media relation with cached array', function (): void {
    $tenant = Tenant::factory()->create(['is_default' => true]);

    $tenant->addMedia(Illuminate\Http\UploadedFile::fake()->image('logo.png'))
        ->toMediaCollection('logo');

    Cache::memo()->forget('default_' . morph_alias(Tenant::class));

    $default = resolve_static(Tenant::class, 'default');

    expect($default)->not->toBeNull();
    expect($default->getFirstMedia('logo'))->toBeInstanceOf(Spatie\MediaLibrary\MediaCollections\Models\Media::class);
});

test('deleting default model invalidates cache', function (): void {
    $vatRate = VatRate::factory()->create(['is_default' => true]);

    expect(VatRate::default()->getKey())->toBe($vatRate->getKey());

    $vatRate->delete();

    expect(VatRate::default()?->getKey())->not->toBe($vatRate->getKey());
});

test('default keeps array casts of the cached model', function (): void {
    Tenant::query()->update(['is_default' => false]);
    Tenant::factory()->create([
        'is_default' => true,
        'opening_hours' => ['monday' => '08:00'],
    ]);

    expect(Tenant::default()->opening_hours)->toBe(['monday' => '08:00']);
});

test('changing another attribute of the default model refreshes the cached default', function (): void {
    $priceList = PriceList::factory()->create(['is_default' => true, 'is_net' => true]);

    expect(PriceList::default()->is_net)->toBeTrue();

    $priceList->update(['is_net' => false]);

    expect(PriceList::default()->is_net)->toBeFalse();
});

test('default is refreshed after commit when the old state was cached during the transaction', function (): void {
    $priceList = PriceList::factory()->create(['is_default' => true, 'is_net' => true]);
    $previousAttributes = PriceList::default()->getAttributes();

    DB::transaction(function () use ($priceList, $previousAttributes): void {
        $priceList->update(['is_net' => false]);

        Cache::memo()->forever('default_' . morph_alias(PriceList::class), $previousAttributes);
    });

    expect(PriceList::default()->is_net)->toBeFalse();
});

test('default read inside a transaction does not survive a rollback', function (): void {
    $priceList = PriceList::factory()->create(['is_default' => true, 'is_net' => true]);
    PriceList::default();

    DB::beginTransaction();
    $priceList->update(['is_net' => false]);
    $defaultInTransaction = PriceList::default();
    DB::rollBack();

    expect($defaultInTransaction->is_net)->toBeFalse()
        ->and(PriceList::default()->is_net)->toBeTrue();
});

test('restoring a former default model keeps its successor as the only default', function (): void {
    $priceList = PriceList::factory()->create(['is_default' => true]);
    $priceList->delete();
    $successor = PriceList::default();

    PriceList::withTrashed()->whereKey($priceList->getKey())->first()->restore();

    expect($successor->getKey())->not->toBe($priceList->getKey())
        ->and(PriceList::query()->where('is_default', true)->pluck('id')->all())->toBe([$successor->getKey()])
        ->and(PriceList::default()->getKey())->toBe($successor->getKey());
});

test('creating a purchase price list keeps the default price list', function (): void {
    $default = PriceList::default();

    $purchasePriceList = PriceList::factory()->create(['is_purchase' => true]);

    expect($purchasePriceList->fresh()->is_purchase)->toBeTrue()
        ->and(PriceList::query()->where('is_default', true)->pluck('id')->all())->toBe([$default->getKey()])
        ->and(PriceList::default()->getKey())->toBe($default->getKey());
});

test('saving a former default model again keeps the current default', function (): void {
    $former = VatRate::factory()->create(['is_default' => true]);
    $current = VatRate::factory()->create(['is_default' => true]);

    $former->update(['name' => 'Former default']);

    expect($current->fresh()->is_default)->toBeTrue()
        ->and(VatRate::default()->getKey())->toBe($current->getKey());
});
