<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('mail_folders', function (Blueprint $table): void {
            $table->boolean('is_junk')->default(false)->after('is_active');
            $table->boolean('is_trash')->default(false)->after('is_sent');
        });
    }

    public function down(): void
    {
        Schema::table('mail_folders', function (Blueprint $table): void {
            $table->dropColumn(['is_trash', 'is_junk']);
        });
    }
};
