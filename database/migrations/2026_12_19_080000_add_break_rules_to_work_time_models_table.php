<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('work_time_models', function (Blueprint $table): void {
            $table->json('break_rules')->nullable()->after('overtime_compensation');
        });
    }

    public function down(): void
    {
        Schema::table('work_time_models', function (Blueprint $table): void {
            $table->dropColumn('break_rules');
        });
    }
};
