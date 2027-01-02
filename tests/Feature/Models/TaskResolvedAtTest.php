<?php

use FluxErp\Actions\Task\ReplicateTask;
use FluxErp\Actions\Task\UpdateTask;
use FluxErp\Models\Task;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->travelTo(now()->startOfSecond());
});

test('a task is resolved when it reaches an end state', function (string $state): void {
    $task = Task::factory()->create(['state' => 'open']);

    expect($task->refresh()->resolved_at)->toBeNull();

    UpdateTask::make([
        'id' => $task->getKey(),
        'state' => $state,
        'start_date' => null,
        'due_date' => null,
    ])
        ->validate()
        ->execute();

    expect($task->refresh()->resolved_at->toDateTimeString())->toBe(now()->toDateTimeString());
})->with(['done', 'canceled']);

test('a task created in an end state is resolved right away', function (): void {
    $task = Task::factory()->create(['state' => 'done']);

    expect($task->refresh()->resolved_at->toDateTimeString())->toBe(now()->toDateTimeString());
});

test('moving a task between states that are no end state does not resolve it', function (): void {
    $task = Task::factory()->create(['state' => 'open']);

    $task->state = 'in_progress';
    $task->save();

    expect($task->refresh()->resolved_at)->toBeNull();
});

test('reopening a task clears the time it was resolved', function (): void {
    $task = Task::factory()->create(['state' => 'done']);

    expect($task->refresh()->resolved_at)->not->toBeNull();

    $task->state = 'in_progress';
    $task->save();

    expect($task->refresh()->resolved_at)->toBeNull();
});

test('editing a resolved task keeps the time it was resolved', function (): void {
    $task = Task::factory()->create(['state' => 'done']);
    $resolvedAt = now()->toDateTimeString();

    $this->travel(2)->days();

    $task = Task::query()->whereKey($task->getKey())->first();
    $task->name = 'Renamed task';
    $task->save();

    expect($task->refresh())
        ->name->toBe('Renamed task')
        ->resolved_at->toDateTimeString()->toBe($resolvedAt);
});

test('editing a task that was done before the column existed leaves it empty', function (): void {
    $task = Task::factory()->create(['state' => 'done']);
    DB::table('tasks')->where('id', $task->getKey())->update(['resolved_at' => null]);

    $task = Task::query()->whereKey($task->getKey())->first();
    $task->name = 'Renamed task';
    $task->save();

    expect($task->refresh())
        ->name->toBe('Renamed task')
        ->resolved_at->toBeNull();
});

test('a replica of a resolved task starts unresolved', function (): void {
    $task = Task::factory()->create(['state' => 'done']);

    $replica = ReplicateTask::make(['id' => $task->getKey()])
        ->validate()
        ->execute();

    expect($replica->refresh())
        ->resolved_at->toBeNull()
        ->and($replica->state::$name)->toBe('open')
        ->and($task->refresh()->resolved_at)->not->toBeNull();
});
