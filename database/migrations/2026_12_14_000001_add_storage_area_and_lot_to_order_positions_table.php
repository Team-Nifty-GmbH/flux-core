<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('order_positions', function (Blueprint $table): void {
            $table->foreignId('storage_area_id')
                ->nullable()
                ->after('warehouse_id')
                ->comment('Storage area a goods receipt of this position is booked into.')
                ->constrained('storage_areas')
                ->nullOnDelete();
            $table->foreignId('lot_id')
                ->nullable()
                ->after('storage_area_id')
                ->comment('Lot a goods receipt of this position is booked into.')
                ->constrained('lots')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_positions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('lot_id');
            $table->dropConstrainedForeignId('storage_area_id');
        });
    }
};
