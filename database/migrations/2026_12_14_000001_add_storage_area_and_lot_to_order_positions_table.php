<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('order_positions', function (Blueprint $table): void {
            $table->foreignId('lot_id')
                ->nullable()
                ->after('ledger_account_id')
                ->constrained('lots')
                ->nullOnDelete();
            $table->foreignId('storage_area_id')
                ->nullable()
                ->after('product_id')
                ->constrained('storage_areas')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_positions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('storage_area_id');
            $table->dropConstrainedForeignId('lot_id');
        });
    }
};
