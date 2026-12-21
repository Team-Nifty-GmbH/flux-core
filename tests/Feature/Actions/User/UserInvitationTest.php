<?php

use FluxErp\Actions\User\CreateUser;
use FluxErp\Actions\User\SendUserInvitation;
use FluxErp\Livewire\Auth\ResetPassword;
use FluxErp\Mail\UserInvitation;
use FluxErp\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function (): void {
    Mail::fake();
});

function inviteUser(array $data = []): User
{
    return CreateUser::make(array_merge([
        'email' => 'jane.doe@example.com',
        'firstname' => 'Jane',
        'lastname' => 'Doe',
        'user_code' => 'JD',
        'send_invitation' => true,
    ], $data))->validate()->execute();
}

function invitationUrl(): string
{
    $url = null;
    Mail::assertQueued(UserInvitation::class, function (UserInvitation $mail) use (&$url): bool {
        $url = $mail->url;

        return true;
    });

    return $url;
}

test('inviting a user needs no password and sends the invitation', function (): void {
    $user = inviteUser();

    expect($user->invited_at)->not->toBeNull()
        ->and($user->password)->not->toBeEmpty();

    Mail::assertQueued(UserInvitation::class, fn (UserInvitation $mail): bool => $mail->hasTo('jane.doe@example.com')
        && str_starts_with($mail->url, route('password.reset'))
        && str_contains($mail->url, 'invitation=1'));
});

test('without an invitation password and user code stay required', function (): void {
    CreateUser::assertValidationErrors(
        ['email' => 'jane.doe@example.com', 'firstname' => 'Jane', 'lastname' => 'Doe'],
        ['password', 'user_code']
    );

    Mail::assertNothingQueued();
});

test('inviting a user still requires a user code', function (): void {
    CreateUser::assertValidationErrors(
        [
            'email' => 'jane.doe@example.com',
            'firstname' => 'Jane',
            'lastname' => 'Doe',
            'send_invitation' => true,
        ],
        'user_code'
    );

    Mail::assertNothingQueued();
});

test('the invitation link sets the password, ends the invitation and works only once', function (): void {
    $user = inviteUser();
    parse_str(parse_url(invitationUrl(), PHP_URL_QUERY), $query);
    auth()->logout();

    Livewire::withQueryParams($query)
        ->test(ResetPassword::class)
        ->set('password', 'NewSecret123')
        ->set('password_confirmation', 'NewSecret123')
        ->call('resetPassword');

    $user->refresh();

    expect(Hash::check('NewSecret123', $user->password))->toBeTrue()
        ->and($user->invited_at)->toBeNull();

    Livewire::withQueryParams($query)
        ->test(ResetPassword::class)
        ->set('password', 'OtherSecret123')
        ->set('password_confirmation', 'OtherSecret123')
        ->call('resetPassword');

    expect(Hash::check('NewSecret123', $user->fresh()->password))->toBeTrue();
});

test('the invitation link is valid for seven days, not for the hour of a reset link', function (): void {
    $user = inviteUser();
    parse_str(parse_url(invitationUrl(), PHP_URL_QUERY), $query);
    auth()->logout();

    $this->travel(6)->days();

    Livewire::withQueryParams($query)
        ->test(ResetPassword::class)
        ->set('password', 'NewSecret123')
        ->set('password_confirmation', 'NewSecret123')
        ->call('resetPassword');

    expect(Hash::check('NewSecret123', $user->fresh()->password))->toBeTrue();
});

test('an expired invitation link sets no password', function (): void {
    $user = inviteUser();
    parse_str(parse_url(invitationUrl(), PHP_URL_QUERY), $query);
    auth()->logout();

    $this->travel(8)->days();

    Livewire::withQueryParams($query)
        ->test(ResetPassword::class)
        ->set('password', 'NewSecret123')
        ->set('password_confirmation', 'NewSecret123')
        ->call('resetPassword');

    expect(Hash::check('NewSecret123', $user->fresh()->password))->toBeFalse()
        ->and($user->fresh()->invited_at)->not->toBeNull();
});

test('an invitation token does not pass as a password reset token', function (): void {
    $user = inviteUser();
    parse_str(parse_url(invitationUrl(), PHP_URL_QUERY), $query);
    unset($query['invitation']);
    auth()->logout();

    Livewire::withQueryParams($query)
        ->test(ResetPassword::class)
        ->set('password', 'NewSecret123')
        ->set('password_confirmation', 'NewSecret123')
        ->call('resetPassword');

    expect(Hash::check('NewSecret123', $user->fresh()->password))->toBeFalse();
});

test('resending replaces the previous link', function (): void {
    $user = inviteUser();
    parse_str(parse_url(invitationUrl(), PHP_URL_QUERY), $first);

    SendUserInvitation::make(['id' => $user->getKey()])->validate()->execute();

    Mail::assertQueued(UserInvitation::class, 2);
    auth()->logout();

    Livewire::withQueryParams($first)
        ->test(ResetPassword::class)
        ->set('password', 'NewSecret123')
        ->set('password_confirmation', 'NewSecret123')
        ->call('resetPassword');

    expect(Hash::check('NewSecret123', $user->fresh()->password))->toBeFalse();
});

test('an inactive user cannot be invited', function (): void {
    $user = User::factory()->create(['is_active' => false]);

    SendUserInvitation::assertValidationErrors(['id' => $user->getKey()], 'id');

    Mail::assertNothingQueued();
});
