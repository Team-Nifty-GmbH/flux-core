<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('employee_days', function (Blueprint $table): void {
            $table->decimal('automatic_break_minutes', 6, 2)->default(0)->after('break_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('employee_days', function (Blueprint $table): void {
            $table->dropColumn('automatic_break_minutes');
        });
    }
};
