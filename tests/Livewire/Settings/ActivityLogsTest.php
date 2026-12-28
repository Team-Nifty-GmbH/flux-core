<?php

use FluxErp\Livewire\Settings\ActivityLogs;
use FluxErp\Models\Activity;
use FluxErp\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

function loggedActivity(array $values): Activity
{
    $id = DB::table('activity_log')->insertGetId(array_merge([
        'log_name' => 'model_events',
        'description' => 'updated',
        'subject_type' => morph_alias(User::class),
        'subject_id' => test()->user->getKey(),
        'event' => 'updated',
        'created_at' => now(),
        'updated_at' => now(),
    ], $values));

    return Activity::query()->whereKey($id)->firstOrFail();
}

test('renders successfully', function (): void {
    Livewire::test(ActivityLogs::class)
        ->assertOk();
});

test('shows old and new values next to the properties', function (): void {
    $activity = loggedActivity([
        'properties' => json_encode(['origin' => 'console']),
        'attribute_changes' => json_encode([
            'attributes' => ['firstname' => 'New'],
            'old' => ['firstname' => 'Old'],
        ]),
    ]);

    Livewire::test(ActivityLogs::class)
        ->call('edit', $activity->getKey())
        ->assertSet('activity.properties', [
            'origin' => 'console',
            'attributes' => ['firstname' => 'New'],
            'old' => ['firstname' => 'Old'],
        ]);
});

test('shows the values of entries that keep them in the properties', function (): void {
    $changes = [
        'attributes' => ['firstname' => 'New'],
        'old' => ['firstname' => 'Old'],
    ];
    $activity = loggedActivity(['properties' => json_encode($changes), 'attribute_changes' => null]);

    Livewire::test(ActivityLogs::class)
        ->call('edit', $activity->getKey())
        ->assertSet('activity.properties', $changes);
});
