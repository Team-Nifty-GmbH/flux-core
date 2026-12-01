<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        foreach (['contact_bank_connections', 'orders', 'purchase_invoices'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->string('account_number')->nullable()->after('bic');
                $table->string('bank_code')->nullable()->after('account_number');
                $table->foreignId('bank_country_id')
                    ->nullable()
                    ->after('bank_code')
                    ->constrained('countries')
                    ->nullOnDelete();
            });
        }

        Schema::table('payment_runs', function (Blueprint $table): void {
            $table->timestamp('exported_at')->nullable()->after('state');
            $table->longText('export_file')->nullable()->after('exported_at');
        });
    }

    public function down(): void
    {
        Schema::table('payment_runs', function (Blueprint $table): void {
            $table->dropColumn(['exported_at', 'export_file']);
        });

        foreach (['contact_bank_connections', 'orders', 'purchase_invoices'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('bank_country_id');
                $table->dropColumn(['account_number', 'bank_code']);
            });
        }
    }
};
