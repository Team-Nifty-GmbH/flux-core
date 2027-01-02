<?php

use FluxErp\Livewire\Task\Task as TaskView;
use FluxErp\Models\Task;
use FluxErp\Models\WorkTime;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->task = Task::factory()->create();
});

test('renders successfully', function (): void {
    Livewire::test(TaskView::class, ['id' => $this->task->id])
        ->assertOk();
});

test('switch tabs', function (): void {
    Livewire::actingAs($this->user)
        ->test(TaskView::class, ['id' => $this->task->id])
        ->cycleTabs('taskTab');
});

test('shows the booked time of the task and keeps it when saving', function (): void {
    foreach ([90, 45] as $minutes) {
        WorkTime::factory()->create([
            'user_id' => $this->user->getKey(),
            'trackable_type' => $this->task->getMorphClass(),
            'trackable_id' => $this->task->getKey(),
            'started_at' => '2026-03-02 08:00:00',
            'ended_at' => Carbon::parse('2026-03-02 08:00:00')->addMinutes($minutes),
            'is_daily_work_time' => false,
            'is_locked' => true,
            'is_pause' => false,
        ]);
    }

    Livewire::actingAs($this->user)
        ->test(TaskView::class, ['id' => $this->task->getKey()])
        ->assertSet('task.booked_time', '02:15')
        ->assertSeeHtml('wire:model="task.booked_time"')
        ->set('task.name', 'Renamed task')
        ->call('save')
        ->assertHasNoErrors()
        ->assertReturned(true)
        ->assertSet('task.booked_time', '02:15');

    expect($this->task->refresh()->name)->toBe('Renamed task');
});

test('shows no booked time for a task without work times', function (): void {
    Livewire::actingAs($this->user)
        ->test(TaskView::class, ['id' => $this->task->getKey()])
        ->assertSet('task.booked_time', '00:00');
});
