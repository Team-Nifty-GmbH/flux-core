<?php

use FluxErp\Livewire\Settings\Users;
use FluxErp\Mail\UserInvitation;
use FluxErp\Models\User;
use Illuminate\Support\Facades\Mail;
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

test('invites a user without password', function (): void {
    Mail::fake();

    Livewire::test(Users::class)
        ->call('edit')
        ->set('userForm.firstname', 'Jane')
        ->set('userForm.lastname', 'Doe')
        ->set('userForm.email', 'jane.doe@example.com')
        ->set('userForm.user_code', 'JD')
        ->set('userForm.send_invitation', true)
        ->call('save')
        ->assertReturned(true);

    $user = User::query()->where('email', 'jane.doe@example.com')->first();

    expect($user->invited_at)->not->toBeNull()
        ->and($user->user_code)->toBe('JD');
    Mail::assertQueued(UserInvitation::class, fn (UserInvitation $mail): bool => $mail->hasTo('jane.doe@example.com'));
});

test('resends the invitation from the list', function (): void {
    Mail::fake();
    $user = User::factory()->create(['is_active' => true, 'invited_at' => now()->subDay()]);

    Livewire::test(Users::class)
        ->call('resendInvitation', $user->getKey())
        ->assertHasNoErrors();

    Mail::assertQueued(UserInvitation::class, fn (UserInvitation $mail): bool => $mail->hasTo($user->email));
    expect($user->fresh()->invited_at->isToday())->toBeTrue();
});
