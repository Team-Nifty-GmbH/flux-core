<?php

use FluxErp\Jobs\ArtisanJob;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

return new class() extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! DB::table('media')->exists()) {
            return;
        }

        try {
            if (Artisan::call('flux:move-media-to-private-disk') !== 0) {
                report(new RuntimeException('Some media could not be moved to the private disk.'));
            }
        } catch (Throwable $e) {
            report($e);
        }

        ArtisanJob::dispatch('flux:move-media-to-private-disk')->delay(now()->addHour());
    }

    public function down(): void {}
};
