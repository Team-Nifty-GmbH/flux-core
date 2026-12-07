<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class() extends Migration
{
    public function up(): void
    {
        // Contacts lost their tenant_id, so their number ranges are looked up with tenant_id = null.
        // The customer_number range was moved in 2026_03_03_164734, debtor and creditor ranges were not,
        // which made new contacts start a second range at 1.
        foreach (['debtor_number', 'creditor_number'] as $type) {
            $keep = DB::table('serial_number_ranges')
                ->where('model_type', 'contact')
                ->where('type', $type)
                ->whereNull('model_id')
                ->whereNull('deleted_at')
                ->orderByDesc('current_number')
                ->value('id');

            if (! $keep) {
                continue;
            }

            // Delete first, a range created with tenant_id = null already holds the unique_key
            DB::table('serial_number_ranges')
                ->where('model_type', 'contact')
                ->where('type', $type)
                ->whereNull('model_id')
                ->where('id', '!=', $keep)
                ->delete();

            DB::table('serial_number_ranges')
                ->where('id', $keep)
                ->update([
                    'tenant_id' => null,
                    'unique_key' => 'contact..' . $type . '.',
                ]);
        }
    }

    public function down(): void {}
};
