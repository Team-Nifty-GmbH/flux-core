<?php

use FluxErp\Actions\WorkTime\UpdateWorkTime;
use FluxErp\Livewire\WorkTime as WorkTimeComponent;
use FluxErp\Models\Permission;
use FluxErp\Models\User;
use FluxErp\Models\WorkTime;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function (): void {
    Permission::findOrCreate('action.locked_work_time.update', 'sanctum');
    $this->lockedUpdatePermission = Permission::findOrCreate('action.locked_work_time.update', 'web');

    $this->colleague = User::factory()->create();
    $this->colleagueWorkTime = app(WorkTime::class)->create([
        'user_id' => $this->colleague->getKey(),
        'name' => 'Colleague task',
        'started_at' => now()->subHour()->toDateTimeString(),
        'is_daily_work_time' => true,
        'is_locked' => false,
    ]);
});

test('work time actions in the component are limited to own entries', function (string $method): void {
    Livewire::test(WorkTimeComponent::class)
        ->call($method, $this->colleagueWorkTime->getKey())
        ->assertForbidden();

    expect($this->colleagueWorkTime->refresh())
        ->is_locked->toBeFalse()
        ->ended_at->toBeNull();
})->with(['continue', 'edit', 'pause', 'stop']);

test('updating a work time of another user is refused', function (): void {
    expect(fn () => UpdateWorkTime::make([
        'id' => $this->colleagueWorkTime->getKey(),
        'ended_at' => now()->toDateTimeString(),
        'is_locked' => true,
    ])->validate())->toThrow(ValidationException::class);
});

test('the locked work time update permission may update work times of other users', function (): void {
    $this->user->givePermissionTo($this->lockedUpdatePermission);

    $updated = UpdateWorkTime::make([
        'id' => $this->colleagueWorkTime->getKey(),
        'ended_at' => now()->toDateTimeString(),
        'is_locked' => true,
    ])->validate()->execute();

    expect($updated->is_locked)->toBeTrue();
});
