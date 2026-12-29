<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('mail_folders', function (Blueprint $table): void {
            $table->foreignId('purchase_invoice_mail_folder_id')
                ->nullable()
                ->after('parent_id')
                ->constrained('mail_folders')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mail_folders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('purchase_invoice_mail_folder_id');
        });
    }
};
