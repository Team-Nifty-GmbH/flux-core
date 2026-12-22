<?php

use FluxErp\Models\Address;
use FluxErp\Models\Contact;

beforeEach(function (): void {
    $this->address = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'email' => 'portal@example.com',
        'password' => 'secret-password',
        'can_login' => true,
        'remember_token' => 'remember-me',
    ]);
});

test('credentials are not serialized', function (): void {
    expect($this->address->fresh()->toArray())
        ->toHaveKey('email')
        ->not->toHaveKey('password')
        ->not->toHaveKey('remember_token');
});

test('credentials are left out of the search index', function (): void {
    expect($this->address->toSearchableArray())
        ->toHaveKey('email')
        ->not->toHaveKey('password')
        ->not->toHaveKey('remember_token');
});
