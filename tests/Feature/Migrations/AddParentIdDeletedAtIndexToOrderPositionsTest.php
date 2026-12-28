<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function orderPositionIndexMigration(): object
{
    return require __DIR__
        . '/../../../database/migrations/2026_12_26_200000_add_parent_id_deleted_at_index_to_order_positions_table.php';
}

// Schema changes end the test transaction, so the next test migrates the database again.
// Both cases share one test to pay for that only once.
test('the index migration runs up, down and up again', function (): void {
    $migration = orderPositionIndexMigration();

    try {
        $migration->down();
        expect(Schema::hasIndex('order_positions', ['parent_id', 'deleted_at']))->toBeFalse()
            ->and(Schema::hasIndex('order_positions', ['parent_id']))->toBeTrue();

        $migration->up();

        // The composite index is now the only one left for the foreign key column.
        Schema::table(
            'order_positions',
            fn (Blueprint $table) => $table->dropIndex('order_positions_parent_id_foreign')
        );

        $migration->down();
        expect(Schema::hasIndex('order_positions', ['parent_id', 'deleted_at']))->toBeFalse()
            ->and(Schema::hasIndex('order_positions', ['parent_id']))->toBeTrue();
    } finally {
        $migration->up();
    }

    expect(Schema::hasIndex('order_positions', ['parent_id', 'deleted_at']))->toBeTrue();
});

test('children of an order position are looked up by an index on parent and deletion', function (): void {
    expect(Schema::hasIndex('order_positions', ['parent_id', 'deleted_at']))->toBeTrue();
});

test('an existing index is kept as it is', function (): void {
    DB::enableQueryLog();
    orderPositionIndexMigration()->up();
    $statements = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_starts_with(strtolower($query), 'alter'));

    expect($statements)->toBeEmpty();
});
