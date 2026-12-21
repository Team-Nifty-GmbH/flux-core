<?php

use FluxErp\Livewire\Address\Activities;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Token;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use TeamNiftyGmbH\DataTable\Helpers\Icon;

test('renders successfully', function (): void {
    Livewire::test(Activities::class)
        ->assertOk();
});

test('shows the token name when an api token caused the activity', function (): void {
    $address = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
    ]);
    $token = app(Token::class)->create(['name' => 'printer-bridge']);

    DB::table('activity_log')->insert([
        'log_name' => 'default',
        'description' => 'updated',
        'subject_type' => morph_alias(Address::class),
        'subject_id' => $address->getKey(),
        'causer_type' => morph_alias(Token::class),
        'causer_id' => $token->getKey(),
        'event' => 'updated',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $activities = Livewire::test(Activities::class, ['modelId' => $address->getKey()])
        ->get('activities');

    // latest first: the token activity sits above the "created" entry of the factory
    expect(data_get($activities, '0.causer.name'))->toBe('printer-bridge')
        ->and(data_get($activities, '0.causer.avatar_url'))->toBe(Icon::make('user')->getUrl());
});
