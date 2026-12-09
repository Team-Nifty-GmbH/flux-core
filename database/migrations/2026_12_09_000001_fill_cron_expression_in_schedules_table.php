<?php

use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class() extends Migration
{
    public function up(): void
    {
        DB::table('schedules')
            ->whereNull('cron_expression')
            ->whereNotNull('cron->methods->basic')
            ->select(['id', 'cron'])
            ->orderBy('id')
            ->each(function (object $schedule): void {
                $cron = json_decode($schedule->cron, true);
                $event = app(Event::class, ['mutex' => app(CacheEventMutex::class), 'command' => '']);

                try {
                    foreach (data_get($cron, 'methods') ?? [] as $key => $method) {
                        if (! $method) {
                            continue;
                        }

                        $parameters = data_get($cron, 'parameters.' . $key) ?? [];
                        $event = $event->{$method}(...$parameters);
                    }
                } catch (Throwable) {
                    return;
                }

                DB::table('schedules')
                    ->where('id', $schedule->id)
                    ->update(['cron_expression' => $event->expression]);
            });
    }

    public function down(): void {}
};
