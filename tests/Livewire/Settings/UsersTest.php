<?php

use FluxErp\Livewire\Settings\Users;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::test(Users::class)
        ->assertOk();
});

test('creates an active user when the active checkbox is left untouched', function (): void {
    Livewire::test(Users::class)
        ->call('edit')
        ->assertSet('userForm.is_active', true)
        ->set('userForm.firstname', 'Lisa')
        ->set('userForm.lastname', 'Kohl')
        ->set('userForm.email', 'lisa.kohl@example.com')
        ->set('userForm.user_code', 'LK')
        ->set('userForm.password', 'Secret123')
        ->set('userForm.password_confirmation', 'Secret123')
        ->call('save')
        ->assertReturned(true);

    $this->assertDatabaseHas('users', ['email' => 'lisa.kohl@example.com', 'is_active' => true]);
});
