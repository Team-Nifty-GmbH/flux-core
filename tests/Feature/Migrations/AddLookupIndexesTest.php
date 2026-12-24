<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('lookup columns have an index', function (string $table, array $columns): void {
    expect(Schema::hasIndex($table, $columns))->toBeTrue();
})->with([
    ['communications', ['uuid']],
    ['contacts', ['customer_number']],
    ['contacts', ['creditor_number']],
    ['contacts', ['debtor_number']],
    ['products', ['product_number']],
    ['products', ['ean']],
    ['serial_numbers', ['serial_number']],
    ['stock_postings', ['warehouse_id', 'product_id']],
    ['work_times', ['user_id', 'is_locked', 'is_daily_work_time']],
]);

test('running the lookup index migration again changes nothing', function (): void {
    $migration = require __DIR__ . '/../../../database/migrations/2026_12_24_180000_add_lookup_indexes.php';

    DB::enableQueryLog();
    $migration->up();
    $statements = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_starts_with(strtolower($query), 'alter'));

    expect($statements)->toBeEmpty();
});
