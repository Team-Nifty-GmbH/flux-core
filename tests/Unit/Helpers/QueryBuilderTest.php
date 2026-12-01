<?php

use FluxErp\Helpers\QueryBuilder;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder as SpatieQueryBuilder;

test('v7 allowedFields rejects array and accepts spread', function (): void {
    $qb = SpatieQueryBuilder::for(FluxErp\Models\User::class);

    expect(fn () => $qb->allowedFields(['id', 'name']))->toThrow(TypeError::class);

    $result = SpatieQueryBuilder::for(FluxErp\Models\User::class)->allowedFields(...['id', 'name']);
    expect($result)->toBeInstanceOf(SpatieQueryBuilder::class);
});

test('v7 allowedIncludes rejects array and accepts spread', function (): void {
    expect(fn () => SpatieQueryBuilder::for(FluxErp\Models\User::class)->allowedIncludes(['media']))
        ->toThrow(TypeError::class);

    $result = SpatieQueryBuilder::for(FluxErp\Models\User::class)->allowedIncludes(...['media']);
    expect($result)->toBeInstanceOf(SpatieQueryBuilder::class);
});

test('v7 allowedFilters rejects array and accepts spread', function (): void {
    $filters = [AllowedFilter::exact('id'), AllowedFilter::partial('name')];

    expect(fn () => SpatieQueryBuilder::for(FluxErp\Models\User::class)->allowedFilters($filters))
        ->toThrow(TypeError::class);

    $result = SpatieQueryBuilder::for(FluxErp\Models\User::class)->allowedFilters(...$filters);
    expect($result)->toBeInstanceOf(SpatieQueryBuilder::class);
});

test('v7 allowedSorts rejects array and accepts spread', function (): void {
    expect(fn () => SpatieQueryBuilder::for(FluxErp\Models\User::class)->allowedSorts(['id', 'name']))
        ->toThrow(TypeError::class);

    $result = SpatieQueryBuilder::for(FluxErp\Models\User::class)->allowedSorts(...['id', 'name']);
    expect($result)->toBeInstanceOf(SpatieQueryBuilder::class);
});

test('QueryBuilder::filterModel works with spatie query builder v7', function (): void {
    $user = new FluxErp\Models\User();
    $request = new Illuminate\Http\Request();

    $result = QueryBuilder::filterModel($user, $request);

    expect($result)->toBeInstanceOf(SpatieQueryBuilder::class);
});

test('QueryBuilder::filterModel does not filter by encrypted attributes', function (): void {
    $request = new Illuminate\Http\Request(['filter' => ['iban' => 'DE89']]);

    expect(
        fn () => QueryBuilder::filterModel(app(FluxErp\Models\User::class), $request)
            ->get()
    )
        ->toThrow(Spatie\QueryBuilder\Exceptions\InvalidFilterQuery::class);
});

test('QueryBuilder::filterModel does not sort by encrypted attributes', function (): void {
    $request = new Illuminate\Http\Request(['sort' => 'iban']);

    expect(
        fn () => QueryBuilder::filterModel(app(FluxErp\Models\User::class), $request)
            ->get()
    )
        ->toThrow(Spatie\QueryBuilder\Exceptions\InvalidSortQuery::class);
});

test('QueryBuilder::filterModel still filters and sorts by plain attributes', function (): void {
    $request = new Illuminate\Http\Request([
        'filter' => ['firstname' => 'x'],
        'sort' => 'firstname',
    ]);

    expect(
        QueryBuilder::filterModel(app(FluxErp\Models\User::class), $request)
            ->get()
    )
        ->toBeInstanceOf(Illuminate\Support\Collection::class);
});
