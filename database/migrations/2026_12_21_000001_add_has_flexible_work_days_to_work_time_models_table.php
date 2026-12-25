<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('work_time_models', function (Blueprint $table): void {
            $table->boolean('has_flexible_work_days')->default(false)->after('has_fixed_hours');
        });
    }

    public function down(): void
    {
        Schema::table('work_time_models', function (Blueprint $table): void {
            $table->dropColumn('has_flexible_work_days');
        });
    }
};
