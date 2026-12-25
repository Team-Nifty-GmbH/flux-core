<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    /**
     * table => [[columns, index name, prefix length for text columns]]
     */
    protected array $indexes = [
        'communications' => [
            [['uuid'], 'communications_uuid_index', null],
        ],
        'contacts' => [
            [['customer_number'], 'contacts_customer_number_index', null],
            [['creditor_number'], 'contacts_creditor_number_index', null],
            [['debtor_number'], 'contacts_debtor_number_index', null],
        ],
        'products' => [
            [['product_number'], 'products_product_number_index', 64],
            [['ean'], 'products_ean_index', 32],
        ],
        'serial_numbers' => [
            [['serial_number'], 'serial_numbers_serial_number_index', null],
        ],
        'stock_postings' => [
            [['warehouse_id', 'product_id'], 'stock_postings_warehouse_id_product_id_index', null],
        ],
        'work_times' => [
            [
                ['user_id', 'is_daily_work_time', 'is_locked'],
                'work_times_user_id_is_daily_work_time_is_locked_index',
                null,
            ],
        ],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $tableName => $indexes) {
            $missing = array_filter(
                $indexes,
                fn (array $index): bool => ! Schema::hasIndex($tableName, $index[0])
            );

            if (! $missing) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($missing): void {
                foreach ($missing as [$columns, $indexName, $prefixLength]) {
                    if ($prefixLength) {
                        $table->rawIndex($columns[0] . '(' . $prefixLength . ')', $indexName);
                    } else {
                        $table->index($columns, $indexName);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->indexes, true) as $tableName => $indexes) {
            $existing = array_filter(
                $indexes,
                fn (array $index): bool => Schema::hasIndex($tableName, $index[1])
            );

            if (! $existing) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName, $existing): void {
                foreach ($existing as [$columns, $indexName]) {
                    // The first column of a composite index carries a foreign key. Its own
                    // index can be gone, then the composite one is the only index left for
                    // the key and has to be replaced before it is dropped.
                    if (count($columns) > 1 && ! Schema::hasIndex($tableName, [$columns[0]])) {
                        $table->index([$columns[0]], $tableName . '_' . $columns[0] . '_foreign');
                    }

                    $table->dropIndex($indexName);
                }
            });
        }
    }
};
