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

test('schedules pruning for failed jobs only', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->sole(fn (Event $event): bool => str_contains((string) $event->command, 'model:prune'));

    expect($event->command)->toEndWith("model:prune --model='" . FailedJob::class . "'")
        ->and($event->expression)->toBe('45 3 * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->runInBackground)->toBeTrue();
});

test('prunes failed jobs after the retention period and keeps the activity log', function (
    ?int $configured,
    array $kept,
    array $pruned
): void {
    if (! is_null($configured)) {
        config(['flux.failed_jobs.retention_days' => $configured]);
    }

    $keptIds = array_map(failedJobDaysAgo(...), $kept);
    $prunedIds = array_map(failedJobDaysAgo(...), $pruned);

    $activity = activity()->log('old');
    $activity->forceFill(['event' => 'updated', 'created_at' => now()->subYears(3)])->saveQuietly();

    Artisan::call('model:prune', ['--model' => [FailedJob::class]]);

    expect(FailedJob::query()->whereKey($keptIds)->count())->toBe(count($kept))
        ->and(FailedJob::query()->whereKey($prunedIds)->count())->toBe(0)
        ->and($activity->fresh())->not->toBeNull();
})->with([
    'default of 90 days' => [null, [1, 89], [91, 400]],
    'configured' => [10, [9], [11]],
    'zero keeps everything' => [0, [1, 400], []],
]);
