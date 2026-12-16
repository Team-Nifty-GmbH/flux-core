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
            $table->boolean('is_shown_on_documents')->default(false)->after('is_virtual');
            $table->unsignedInteger('order_column')->nullable()->after('is_shown_on_documents');
        });

        // Keep the current print of a tenant with a single bank connection:
        // its first bank connection stays on the documents, every further one is opt in.
        $firstBankConnectionIds = DB::table('bank_connection_tenant')
            ->selectRaw('MIN(pivot_id) AS pivot_id')
            ->groupBy('tenant_id');

        DB::table('bank_connections')
            ->whereIn(
                'id',
                DB::table('bank_connection_tenant')
                    ->select('bank_connection_id')
                    ->whereIn('pivot_id', $firstBankConnectionIds)
            )
            ->update(['is_shown_on_documents' => true]);
    }

    public function down(): void
    {
        Schema::table('bank_connections', function (Blueprint $table): void {
            $table->dropColumn(['is_shown_on_documents', 'order_column']);
        });
    }
};
