<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class() extends Migration
{
    public function up(): void
    {
        // Orders booked as paid or overpaid are no longer held by their payment runs
        DB::table('order_payment_run')
            ->whereIn(
                'order_id',
                DB::table('orders')
                    ->whereIn('payment_state', ['paid', 'overpaid'])
                    ->select('id')
            )
            ->update(['is_settled' => true]);

        // An open order can only sit in an open or pending run after a payment and its reversal
        DB::table('order_payment_run')
            ->whereIn(
                'order_id',
                DB::table('orders')
                    ->where('payment_state', 'open')
                    ->select('id')
            )
            ->whereIn(
                'payment_run_id',
                DB::table('payment_runs')
                    ->whereIn('state', ['open', 'pending'])
                    ->select('id')
            )
            ->update(['is_settled' => true]);
    }

    public function down(): void
    {
        //
    }
};
