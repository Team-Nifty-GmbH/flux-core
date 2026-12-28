<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('order_positions', ['parent_id', 'deleted_at'])) {
            return;
        }

        Schema::table('order_positions', function (Blueprint $table): void {
            $table->index(['parent_id', 'deleted_at']);
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('order_positions', ['parent_id', 'deleted_at'])) {
            return;
        }

        Schema::table('order_positions', function (Blueprint $table): void {
            // The foreign key on parent_id needs an index. Its own one can be gone,
            // then the composite one has to be replaced before it is dropped.
            if (! Schema::hasIndex('order_positions', ['parent_id'])) {
                $table->index('parent_id', 'order_positions_parent_id_foreign');
            }

            $table->dropIndex(['parent_id', 'deleted_at']);
        });
    }
};
