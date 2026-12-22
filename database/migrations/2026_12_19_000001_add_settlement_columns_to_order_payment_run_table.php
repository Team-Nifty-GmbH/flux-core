<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('order_payment_run', function (Blueprint $table): void {
            $table->decimal('total_paid_at_entry', 40, 10)->nullable()->after('amount');
            $table->boolean('is_settled')->default(false)->after('success');
        });
    }

    public function down(): void
    {
        Schema::table('order_payment_run', function (Blueprint $table): void {
            $table->dropColumn(['total_paid_at_entry', 'is_settled']);
        });
    }
};
