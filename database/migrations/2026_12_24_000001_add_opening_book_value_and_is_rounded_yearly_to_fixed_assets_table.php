<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('fixed_assets', function (Blueprint $table): void {
            $table->decimal('opening_book_value', 40, 10)
                ->nullable()
                ->after('residual_value');
            $table->boolean('is_rounded_yearly')
                ->default(false)
                ->after('useful_life_months');
        });
    }

    public function down(): void
    {
        Schema::table('fixed_assets', function (Blueprint $table): void {
            $table->dropColumn(['opening_book_value', 'is_rounded_yearly']);
        });
    }
};
