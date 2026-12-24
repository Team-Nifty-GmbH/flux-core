<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('salary_components', function (Blueprint $table): void {
            $table->foreignId('wage_type_id')
                ->nullable()
                ->after('employee_id')
                ->constrained('wage_types')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('salary_components', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('wage_type_id');
        });
    }
};
