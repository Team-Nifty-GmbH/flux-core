<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration
{
    public function up(): void
    {
        Schema::table('bank_connections', function (Blueprint $table): void {
            $table->unsignedInteger('sort_number')->nullable()->after('credit_limit');
            $table->boolean('is_shown_on_documents')->default(false)->after('is_active');
        });

        // Keep the current print of a tenant with a single bank account:
        // its first active real bank account stays on the documents, every further one is opt in.
        $firstPivotIds = DB::table('bank_connection_tenant')
            ->join('bank_connections', 'bank_connections.id', '=', 'bank_connection_tenant.bank_connection_id')
            ->where('bank_connections.is_active', true)
            ->where('bank_connections.is_virtual', false)
            ->whereNotNull('bank_connections.iban')
            ->whereNull('bank_connections.deleted_at')
            ->groupBy('bank_connection_tenant.tenant_id')
            ->selectRaw('MIN(bank_connection_tenant.pivot_id) AS pivot_id')
            ->pluck('pivot_id')
            ->all();

        DB::table('bank_connections')
            ->whereIntegerInRaw(
                'id',
                DB::table('bank_connection_tenant')
                    ->whereIntegerInRaw('pivot_id', $firstPivotIds)
                    ->pluck('bank_connection_id')
                    ->all()
            )
            ->update(['is_shown_on_documents' => true]);
    }

    public function down(): void
    {
        Schema::table('bank_connections', function (Blueprint $table): void {
            $table->dropColumn(['is_shown_on_documents', 'sort_number']);
        });
    }
};
