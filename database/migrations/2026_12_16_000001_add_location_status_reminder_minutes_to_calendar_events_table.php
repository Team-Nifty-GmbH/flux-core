<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('calendar_events', function (Blueprint $table): void {
            $table->string('location')->nullable()->after('description');
            $table->string('status')->default('busy')->after('location');
            $table->unsignedInteger('reminder_minutes')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('calendar_events', function (Blueprint $table): void {
            $table->dropColumn(['location', 'status', 'reminder_minutes']);
        });
    }
};
