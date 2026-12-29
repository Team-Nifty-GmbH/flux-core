<?php

use FluxErp\Models\Product;

test('parent.is_variant_parent flips to true when its first child is saved', function (): void {
    $parent = Product::factory()->create(['parent_id' => null]);
    expect($parent->fresh()->is_variant_parent)->toBeFalse();

    Product::factory()->create(['parent_id' => $parent->getKey()]);

    expect($parent->fresh()->is_variant_parent)->toBeTrue();
});

test('is_variant_parent stays true after the last variant is deactivated', function (): void {
    $parent = Product::factory()->create(['parent_id' => null]);
    $variant = Product::factory()->create([
        'parent_id' => $parent->getKey(),
        'is_active' => true,
    ]);

    expect($parent->fresh()->is_variant_parent)->toBeTrue();

    $variant->update(['is_active' => false]);

    expect($parent->fresh()->is_variant_parent)->toBeTrue();
});

test('is_variant_parent stays true after the last variant is deleted', function (): void {
    $parent = Product::factory()->create(['parent_id' => null]);
    $variant = Product::factory()->create(['parent_id' => $parent->getKey()]);

    $variant->delete();

    expect($parent->fresh()->is_variant_parent)->toBeTrue();
});

test('is_variant_parent does not flip on standalone products', function (): void {
    $product = Product::factory()->create(['parent_id' => null]);
    expect($product->fresh()->is_variant_parent)->toBeFalse();
});

test('migration releases parents whose variants were gone before the flag existed', function (): void {
    $releasedByDeletion = Product::factory()->create(['is_variant_parent' => true, 'created_at' => '2024-01-01']);
    Product::factory()->create(['parent_id' => $releasedByDeletion->getKey()])
        ->forceFill(['deleted_at' => '2024-11-08 07:57:35'])
        ->saveQuietly();
    $releasedWithoutChildren = Product::factory()->create(['is_variant_parent' => true, 'created_at' => '2024-01-01']);

    (require __DIR__ . '/../../database/migrations/2026_12_23_100000_release_orphaned_variant_parents_in_products_table.php')->up();

    expect($releasedByDeletion->fresh()->is_variant_parent)->toBeFalse()
        ->and($releasedWithoutChildren->fresh()->is_variant_parent)->toBeFalse();
});

test('migration keeps parents that have variants or lost them after the flag existed', function (): void {
    $withVariant = Product::factory()->create(['created_at' => '2024-01-01']);
    Product::factory()->create(['parent_id' => $withVariant->getKey(), 'is_active' => false]);
    Product::factory()->create(['parent_id' => $withVariant->getKey()])
        ->forceFill(['deleted_at' => '2024-11-08'])
        ->saveQuietly();

    $undecided = Product::factory()->create(['created_at' => '2024-01-01']);
    Product::factory()->create(['parent_id' => $undecided->getKey()])
        ->forceFill(['deleted_at' => '2024-11-08'])
        ->saveQuietly();
    Product::factory()->create(['parent_id' => $undecided->getKey()])
        ->forceFill(['deleted_at' => '2026-10-22 13:39:51'])
        ->saveQuietly();

    $awaitingVariants = Product::factory()->create(['is_variant_parent' => true, 'created_at' => '2026-12-01']);

    (require __DIR__ . '/../../database/migrations/2026_12_23_100000_release_orphaned_variant_parents_in_products_table.php')->up();

    expect($withVariant->fresh()->is_variant_parent)->toBeTrue()
        ->and($undecided->fresh()->is_variant_parent)->toBeTrue()
        ->and($awaitingVariants->fresh()->is_variant_parent)->toBeTrue();
});
