<?php

use FluxErp\Livewire\DataTables\TaskList;
use FluxErp\Models\Task;
use FluxErp\Models\WorkTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function bookTaskTime(Task $task, int $minutes): WorkTime
{
    return WorkTime::factory()->create([
        'user_id' => auth()->id(),
        'trackable_type' => $task->getMorphClass(),
        'trackable_id' => $task->getKey(),
        'started_at' => '2026-03-02 08:00:00',
        'ended_at' => Carbon::parse('2026-03-02 08:00:00')->addMinutes($minutes),
        'is_daily_work_time' => false,
        'is_locked' => true,
        'is_pause' => false,
    ]);
}

test('renders successfully', function (): void {
    Livewire::test(TaskList::class)
        ->assertOk();
});

test('shows the booked time next to the time budget', function (): void {
    $task = Task::factory()->create(['time_budget' => '3:00']);
    bookTaskTime($task, 90);
    bookTaskTime($task, 45);
    bookTaskTime($task, 600)->delete();
    $untracked = Task::factory()->create(['time_budget' => null]);

    $component = Livewire::test(TaskList::class)
        ->call('loadData')
        ->assertOk();

    $rows = collect($component->instance()->getDataForTesting()['data'])->keyBy('id');

    expect(data_get($rows, $task->getKey() . '.work_times_sum_total_time_ms.display'))->toBe('02:15')
        ->and(data_get($rows, $task->getKey() . '.time_budget'))->toBe('3:00')
        ->and(data_get($rows, $untracked->getKey() . '.work_times_sum_total_time_ms'))->toBeNull()
        ->and($component->instance()->getColLabels()['work_times_sum_total_time_ms'])->toBe('Booked Time');
});

test('translates the label of the booked time', function (): void {
    app()->setLocale('de');

    $labels = Livewire::test(TaskList::class)->instance()->getColLabels();

    expect($labels['work_times_sum_total_time_ms'])->toBe('Gebuchte Zeit');
});

test('reads the booked time of all rows with the query of the list', function (): void {
    Task::factory()->count(3)->create()->each(fn (Task $task) => bookTaskTime($task, 30));

    $component = Livewire::test(TaskList::class);

    DB::enableQueryLog();
    DB::flushQueryLog();

    $component->call('loadData');

    $queries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_contains($query, '`work_times`'));
    DB::disableQueryLog();

    expect($component->instance()->getDataForTesting()['data'])->toHaveCount(3)
        ->and($queries)->toHaveCount(1)
        ->and($queries->first())->toContain('sum(`work_times`.`total_time_ms`)')
        ->toContain('from `tasks`');
});

test('does not sum the booked time while the column is hidden', function (): void {
    bookTaskTime(Task::factory()->create(), 30);

    $component = Livewire::test(TaskList::class)
        ->set('enabledCols', ['name']);

    DB::enableQueryLog();
    DB::flushQueryLog();

    $component->call('loadData');

    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($queries->filter(fn (string $query): bool => str_contains($query, '`tasks`')))->not->toBeEmpty()
        ->and($queries->filter(fn (string $query): bool => str_contains($query, '`work_times`')))->toBeEmpty();
});
