<?php

use FluxErp\Models\Task;
use FluxErp\Models\WorkTime;

beforeEach(function (): void {
    $this->task = Task::factory()->create([
        'name' => 'Browser Test Task',
    ]);
});

test('task list loads without js errors', function (): void {
    visit(route('tasks'))
        ->assertRoute('tasks')
        ->assertNoSmoke();
});

test('task list shows data table', function (): void {
    visit(route('tasks'))
        ->assertRoute('tasks')
        ->assertNoSmoke()
        ->assertPresent('[tall-datatable]');
});

test('task detail page loads', function (): void {
    visit(route('tasks.id', ['id' => $this->task->getKey()]))
        ->assertNoSmoke();
});

test('task detail shows task name', function (): void {
    visit(route('tasks.id', ['id' => $this->task->getKey()]))
        ->assertNoSmoke()
        ->assertSee('Browser Test Task');
});

test('task detail shows the booked time', function (): void {
    WorkTime::factory()->create([
        'user_id' => auth()->id(),
        'trackable_type' => $this->task->getMorphClass(),
        'trackable_id' => $this->task->getKey(),
        'started_at' => '2026-03-02 08:00:00',
        'ended_at' => '2026-03-02 10:15:00',
        'is_daily_work_time' => false,
        'is_locked' => true,
        'is_pause' => false,
    ]);

    $bookedTime = visit(route('tasks.id', ['id' => $this->task->getKey()]))
        ->assertNoSmoke()
        ->assertSee('Booked Time')
        ->script(<<<'JS'
            () => document.querySelector('[wire\\:model="task.booked_time"]').value
        JS);

    expect($bookedTime)->toBe('02:15');
});

test('task detail tabs switch without errors', function (): void {
    $page = visit(route('tasks.id', ['id' => $this->task->getKey()]))
        ->assertNoSmoke();

    $page->script(<<<'JS'
        () => {
            const tabs = document.querySelectorAll('[wire\\:click*="tab"]');
            if (tabs.length > 1) tabs[1].click();
        }
    JS);

    $page->assertNoJavascriptErrors();

    $page->script(<<<'JS'
        () => {
            const tabs = document.querySelectorAll('[wire\\:click*="tab"]');
            if (tabs.length > 2) tabs[2].click();
        }
    JS);

    $page->assertNoJavascriptErrors();
});
