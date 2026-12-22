<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('calendar_events', function (Blueprint $table): void {
            $table->string('status')->default('busy')->after('title');
            $table->string('location')->nullable()->after('description');
            $table->unsignedInteger('reminder_minutes')->nullable()->after('location');
        });
    }

    public function down(): void
    {
        Schema::table('calendar_events', function (Blueprint $table): void {
            $table->dropColumn(['status', 'location', 'reminder_minutes']);
        });
    }
};
