<?php

use FluxErp\Models\Contact;

beforeEach(function (): void {
    grantModelPermissions($this->user);
});

test('search redirects to the two factor setup while a forced setup is pending', function (): void {
    $this->user->update(['force_two_factor' => true]);

    $this->post(route('search', Contact::class))
        ->assertRedirect(route('two-factor.setup'));
});

test('search answers 403 to a json request while a forced setup is pending', function (): void {
    $this->user->update(['force_two_factor' => true]);

    $this->postJson(route('search', Contact::class))
        ->assertForbidden()
        ->assertJsonPath('message', 'Two factor setup required');
});

test('access token route answers 403 to a json request while a forced setup is pending', function (): void {
    $this->user->update(['force_two_factor' => true]);

    $this->postJson(route('user.access-token'))
        ->assertForbidden()
        ->assertJsonPath('message', 'Two factor setup required');

    expect($this->user->tokens()->count())->toBe(0);
});

test('search passes once the forced two factor method is configured', function (): void {
    $this->user->update(['force_two_factor' => true]);
    $this->user->createTwoFactorAuth();
    $this->user->confirmTwoFactorAuth($this->user->makeTwoFactorCode());

    $this->actingAs($this->user->fresh(), 'web')
        ->postJson(route('search', Contact::class))
        ->assertOk();
});

test('search passes when two factor is not forced', function (): void {
    $this->postJson(route('search', Contact::class))
        ->assertOk();
});

test('setup page and logout stay reachable while a forced setup is pending', function (): void {
    $this->user->update(['force_two_factor' => true]);

    $this->get(route('two-factor.setup'))
        ->assertOk();

    $this->post(route('logout'))
        ->assertOk();

    $this->assertGuest('web');
});
