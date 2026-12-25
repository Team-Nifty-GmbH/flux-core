<?php

use FluxErp\Actions\Task\DeleteTask;
use FluxErp\Models\Project;
use FluxErp\Models\Task;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->project = Project::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
});

test('a new task counts into the progress and cost of its project', function (): void {
    Task::factory()->create([
        'project_id' => $this->project->getKey(),
        'state' => 'open',
        'progress' => 0.5,
        'total_cost' => 100,
    ]);

    expect($this->project->refresh())
        ->progress->toEqual(0.5)
        ->total_cost->toEqual(100);
});

test('renaming a task does not recalculate its project', function (): void {
    $task = Task::factory()->create([
        'project_id' => $this->project->getKey(),
        'state' => 'open',
        'progress' => 0.5,
        'total_cost' => 100,
    ]);
    $task = Task::query()->whereKey($task->getKey())->first();

    DB::enableQueryLog();
    DB::flushQueryLog();

    $task->name = 'Renamed task';
    $task->save();

    $projectQueries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query) => str_contains($query, '`projects`')
            || str_contains($query, 'sum(')
            || str_contains($query, 'count(')
        );
    DB::disableQueryLog();

    expect($projectQueries->all())->toBe([])
        ->and($task->refresh()->name)->toBe('Renamed task');
});

test('changing the progress of a task recalculates its project', function (): void {
    $task = Task::factory()->create([
        'project_id' => $this->project->getKey(),
        'state' => 'open',
        'progress' => 0,
        'total_cost' => 0,
    ]);
    $task = Task::query()->whereKey($task->getKey())->first();

    $task->progress = 0.25;
    $task->total_cost = 40;
    $task->save();

    expect($this->project->refresh())
        ->progress->toEqual(0.25)
        ->total_cost->toEqual(40);
});

test('moving a task recalculates the old and the new project', function (): void {
    $target = Project::factory()->create([
        'tenant_id' => $this->dbTenant->getKey(),
    ]);
    Task::factory()->create([
        'project_id' => $this->project->getKey(),
        'state' => 'open',
        'progress' => 0,
        'total_cost' => 30,
    ]);
    $task = Task::factory()->create([
        'project_id' => $this->project->getKey(),
        'state' => 'open',
        'progress' => 1,
        'total_cost' => 70,
    ]);
    $task = Task::query()->whereKey($task->getKey())->first();

    $task->project_id = $target->getKey();
    $task->save();

    expect($this->project->refresh())
        ->progress->toEqual(0)
        ->total_cost->toEqual(30)
        ->and($target->refresh())
        ->progress->toEqual(1)
        ->total_cost->toEqual(70);
});

test('deleting and restoring a task recalculates its project', function (): void {
    $task = Task::factory()->create([
        'project_id' => $this->project->getKey(),
        'state' => 'open',
        'progress' => 1,
        'total_cost' => 70,
    ]);

    DeleteTask::make(['id' => $task->getKey()])->validate()->execute();

    expect($this->project->refresh())
        ->progress->toEqual(0)
        ->total_cost->toEqual(0);

    Task::withTrashed()->whereKey($task->getKey())->first()->restore();

    expect($this->project->refresh())
        ->progress->toEqual(1)
        ->total_cost->toEqual(70);
});
