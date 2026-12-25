<?php

use FluxErp\Jobs\ArtisanJob;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class() extends Migration
{
    public function up(): void
    {
        if (! DB::table('media')->exists()) {
            return;
        }

        $command = 'flux:move-media-to-private-disk --max-seconds=45';

        // The delay lets the workers restart with the new code first. The second pass picks up
        // what was still written to the public disk during the update.
        ArtisanJob::dispatch($command)->delay(now()->addMinutes(10));
        ArtisanJob::dispatch($command)->delay(now()->addHours(2));
    }

    public function down(): void {}
};
