<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('ledger_bookings', function (Blueprint $table): void {
            $table->tinyInteger('direction')->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('ledger_bookings', function (Blueprint $table): void {
            $table->dropColumn('direction');
        });
    }
};
