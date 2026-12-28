<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function lookupIndexMigration(): object
{
    return require __DIR__ . '/../../../database/migrations/2026_12_24_180000_add_lookup_indexes.php';
}

function expectLookupIndexesRolledBack(): void
{
    expect(Schema::hasIndex('work_times', ['user_id', 'is_daily_work_time', 'is_locked']))->toBeFalse()
        ->and(Schema::hasIndex('work_times', ['user_id']))->toBeTrue()
        ->and(Schema::hasIndex('stock_postings', ['warehouse_id', 'product_id']))->toBeFalse()
        ->and(Schema::hasIndex('stock_postings', ['warehouse_id']))->toBeTrue()
        ->and(Schema::hasIndex('contacts', ['customer_number']))->toBeFalse();
}

// Schema changes end the test transaction, so the next test migrates the database again.
// Both cases share one test to pay for that only once.
test('the lookup index migration runs up, down and up again', function (): void {
    $migration = lookupIndexMigration();

    try {
        $migration->down();
        expectLookupIndexesRolledBack();

        $migration->up();

        // The composite index is now the only one left for the foreign key columns.
        Schema::table('work_times', fn (Blueprint $table) => $table->dropIndex('work_times_user_id_foreign'));
        Schema::table(
            'stock_postings',
            fn (Blueprint $table) => $table->dropIndex('stock_postings_warehouse_id_foreign')
        );

        $migration->down();
        expectLookupIndexesRolledBack();
    } finally {
        $migration->up();
    }

    expect(Schema::hasIndex('work_times', ['user_id', 'is_daily_work_time', 'is_locked']))->toBeTrue()
        ->and(Schema::hasIndex('stock_postings', ['warehouse_id', 'product_id']))->toBeTrue()
        ->and(Schema::hasIndex('contacts', ['customer_number']))->toBeTrue();
});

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
    ['work_times', ['user_id', 'is_daily_work_time', 'is_locked']],
]);

test('running the lookup index migration again changes nothing', function (): void {
    $migration = lookupIndexMigration();

    DB::enableQueryLog();
    $migration->up();
    $statements = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_starts_with(strtolower($query), 'alter'));

    expect($statements)->toBeEmpty();
});
