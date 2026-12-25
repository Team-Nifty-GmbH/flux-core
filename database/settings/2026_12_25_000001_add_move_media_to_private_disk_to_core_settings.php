<?php

use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class() extends SettingsMigration
{
    public function up(): void
    {
        // Installations with existing files switch it on themselves, after a backup of these files.
        $this->migrator->add('flux.move_media_to_private_disk', ! DB::table('media')->exists());
    }

    public function down(): void
    {
        $this->migrator->delete('flux.move_media_to_private_disk');
    }
};
