<?php

use FluxErp\Models\FailedJob;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

function failedJobDaysAgo(int $days): int
{
    return FailedJob::query()->insertGetId([
        'uuid' => (string) Str::uuid(),
        'connection' => 'redis',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'Exception',
        'failed_at' => now()->subDays($days),
    ]);
}

test('schedules the prune commands daily', function (string $command, string $expression): void {
    $event = collect(app(Schedule::class)->events())
        ->sole(fn (Event $event): bool => str_ends_with((string) $event->command, ' ' . $command));

    expect($event->expression)->toBe($expression)
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->runInBackground)->toBeTrue();
})->with([
    ['model:prune', '45 3 * * *'],
    ['sanctum:prune-expired', '50 3 * * *'],
]);

test('the scheduled command name prunes failed jobs older than 30 days', function (): void {
    $old = failedJobDaysAgo(31);
    $recent = failedJobDaysAgo(29);

    // By name, as the scheduler runs it: Laravel's own command does not know the flux models
    Artisan::call('model:prune');

    expect(FailedJob::query()->whereKey($old)->exists())->toBeFalse()
        ->and(FailedJob::query()->whereKey($recent)->exists())->toBeTrue();
});
