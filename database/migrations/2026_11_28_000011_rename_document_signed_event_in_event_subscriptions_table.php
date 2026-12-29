<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class() extends Migration
{
    public function up(): void
    {
        DB::table('event_subscriptions')
            ->where('event', 'FluxErp\Events\Order\DocumentSignedEvent')
            ->update(['event' => 'FluxErp\Events\DocumentSignedEvent']);
    }

    public function down(): void
    {
        DB::table('event_subscriptions')
            ->where('event', 'FluxErp\Events\DocumentSignedEvent')
            ->update(['event' => 'FluxErp\Events\Order\DocumentSignedEvent']);
    }
};
