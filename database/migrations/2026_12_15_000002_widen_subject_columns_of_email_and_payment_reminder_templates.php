<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('email_templates', function (Blueprint $table): void {
            $table->text('subject')->nullable()->change();
        });

        Schema::table('payment_reminder_texts', function (Blueprint $table): void {
            $table->text('reminder_subject')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('email_templates', function (Blueprint $table): void {
            $table->string('subject')->nullable()->change();
        });

        Schema::table('payment_reminder_texts', function (Blueprint $table): void {
            $table->string('reminder_subject')->nullable()->change();
        });
    }
};
