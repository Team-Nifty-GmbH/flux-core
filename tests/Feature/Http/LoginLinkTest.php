<?php

use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

test('login link authenticates user from cached id instead of serialized model', function (): void {
    $token = 'test-token-' . uniqid();

    Cache::put('login_token_' . $token, [
        'user_type' => $this->user->getMorphClass(),
        'user_id' => $this->user->getKey(),
        'guard' => 'web',
        'intended_url' => route('dashboard'),
    ], now()->addMinutes(15));

    $url = URL::temporarySignedRoute(
        'login-link',
        now()->addMinutes(15),
        ['token' => $token]
    );

    auth()->logout();

    $response = $this->get($url);

    $response->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($this->user);
});

test('login link fails gracefully with invalid token', function (): void {
    $url = URL::temporarySignedRoute(
        'login-link',
        now()->addMinutes(15),
        ['token' => 'nonexistent']
    );

    $response = $this->get($url);

    $response->assertOk();
    $response->assertViewIs('flux::login-link-failed');
});

test('login link does not log in an inactive user', function (): void {
    $token = 'test-token-' . uniqid();

    Cache::put('login_token_' . $token, [
        'user_type' => $this->user->getMorphClass(),
        'user_id' => $this->user->getKey(),
        'guard' => 'web',
        'intended_url' => route('dashboard'),
    ], now()->addMinutes(15));

    $url = URL::temporarySignedRoute(
        'login-link',
        now()->addMinutes(15),
        ['token' => $token]
    );

    auth()->logout();
    $this->user->update(['is_active' => false]);

    $this->get($url)
        ->assertOk()
        ->assertViewIs('flux::login-link-failed');

    $this->assertGuest('web');
});

test('login link only logs in an address that is active and may log in', function (array $attributes, bool $loggedIn): void {
    config([
        'auth.guards.address' => ['driver' => 'session', 'provider' => 'addresses'],
        'auth.providers.addresses' => ['driver' => 'eloquent', 'model' => Address::class],
    ]);

    $address = Address::factory()->create(array_merge(
        [
            'contact_id' => Contact::factory()->create()->getKey(),
            'is_active' => true,
            'can_login' => true,
        ],
        $attributes
    ));
    $token = 'test-token-' . uniqid();

    Cache::put('login_token_' . $token, [
        'user_type' => $address->getMorphClass(),
        'user_id' => $address->getKey(),
        'guard' => 'address',
        'intended_url' => route('dashboard'),
    ], now()->addMinutes(15));

    $response = $this->get(URL::temporarySignedRoute(
        'login-link',
        now()->addMinutes(15),
        ['token' => $token]
    ));

    if ($loggedIn) {
        $response->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($address, 'address');
    } else {
        $response->assertOk()
            ->assertViewIs('flux::login-link-failed');
        $this->assertGuest('address');
    }
})->with([
    'active address' => [[], true],
    'inactive address' => [['is_active' => false], false],
    'address without login' => [['can_login' => false], false],
]);
