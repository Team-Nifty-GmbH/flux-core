<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    /**
     * [table, columns, index name, prefix length for text columns]
     */
    private array $indexes = [
        ['communications', ['uuid'], 'communications_uuid_index', null],
        ['contacts', ['customer_number'], 'contacts_customer_number_index', null],
        ['contacts', ['creditor_number'], 'contacts_creditor_number_index', null],
        ['contacts', ['debtor_number'], 'contacts_debtor_number_index', null],
        ['products', ['product_number'], 'products_product_number_index', 64],
        ['products', ['ean'], 'products_ean_index', 32],
        ['serial_numbers', ['serial_number'], 'serial_numbers_serial_number_index', null],
        [
            'stock_postings',
            ['warehouse_id', 'product_id'],
            'stock_postings_warehouse_id_product_id_index',
            null,
        ],
        [
            'work_times',
            ['user_id', 'is_locked', 'is_daily_work_time'],
            'work_times_user_id_is_locked_is_daily_work_time_index',
            null,
        ],
    ];

    public function up(): void
    {
        foreach ($this->indexes as [$tableName, $columns, $indexName, $prefixLength]) {
            if (Schema::hasIndex($tableName, $columns)) {
                continue;
            }

            Schema::table(
                $tableName,
                function (Blueprint $table) use ($columns, $indexName, $prefixLength): void {
                    if ($prefixLength) {
                        $table->rawIndex($columns[0] . '(' . $prefixLength . ')', $indexName);
                    } else {
                        $table->index($columns, $indexName);
                    }
                }
            );
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->indexes) as [$tableName, , $indexName]) {
            if (! Schema::hasIndex($tableName, $indexName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($indexName): void {
                $table->dropIndex($indexName);
            });
        }
    }
};
