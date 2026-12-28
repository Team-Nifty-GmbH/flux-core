<?php

use FluxErp\Models\Order;
use FluxErp\Models\Product;

test('getColumns returns non-empty collection', function (): void {
    $columns = Product::getColumns();

    expect($columns)->toBeInstanceOf(Illuminate\Support\Collection::class)
        ->not->toBeEmpty();
});

test('getColumns with showHidden returns more columns', function (): void {
    $normal = Product::getColumns()->count();
    $withHidden = Product::getColumns(showHidden: true)->count();

    expect($withHidden)->toBeGreaterThanOrEqual($normal);
});

test('relationships returns array of relation names', function (): void {
    $relations = Order::relationships();

    expect($relations)->toBeArray()->not->toBeEmpty();
});

test('getColumns reads the table definition once per process', function (): void {
    FluxErp\Support\Database\TableColumnCache::flush();

    Illuminate\Support\Facades\DB::enableQueryLog();
    $first = Product::getColumns();
    $first->forget($first->keys()->first());
    $second = Product::getColumns();
    $withHidden = Product::getColumns(showHidden: true);
    $describes = collect(Illuminate\Support\Facades\DB::getQueryLog())
        ->filter(fn (array $query): bool => str_starts_with($query['query'], 'DESCRIBE'));

    expect($describes)->toHaveCount(1)
        ->and($second->count())->toBe($first->count() + 1)
        ->and($withHidden->count())->toBeGreaterThanOrEqual($second->count());
});

test('getColumns reads the table definition again after migrations ran', function (): void {
    Product::getColumns();

    event(new Illuminate\Database\Events\MigrationsEnded('up'));

    Illuminate\Support\Facades\DB::enableQueryLog();
    Product::getColumns();

    expect(
        collect(Illuminate\Support\Facades\DB::getQueryLog())
            ->filter(fn (array $query): bool => str_starts_with($query['query'], 'DESCRIBE'))
    )->toHaveCount(1);
});
