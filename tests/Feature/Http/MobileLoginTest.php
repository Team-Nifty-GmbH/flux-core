<?php

test('mobile login with an empty redirect falls back to the dashboard', function (): void {
    auth()->logout();

    $response = $this->get(route('mobile.login') . '?redirect=');

    $response->assertRedirect(route('dashboard', absolute: false));
    $response->assertSessionMissing('url.intended');
});

test('mobile login stores the redirect as intended url for guests', function (): void {
    auth()->logout();

    $response = $this->get(route('mobile.login', ['redirect' => '/orders']));

    $response->assertRedirect(route('login'));
    $response->assertSessionHas('url.intended', url('/orders'));
});

test('mobile login does not store an external redirect as intended url', function (string $redirect): void {
    auth()->logout();

    $response = $this->get(route('mobile.login', ['redirect' => $redirect]));

    $response->assertRedirect(route('dashboard', absolute: false));
    $response->assertSessionMissing('url.intended');
})->with([
    'https://evil.example/orders',
    '//evil.example/orders',
]);

test('mobile login does not redirect an authenticated user to an external url', function (string $redirect): void {
    $response = $this->get(route('mobile.login', ['redirect' => $redirect]));

    $response->assertRedirect(route('dashboard', absolute: false));
})->with([
    'https://evil.example/orders',
    '//evil.example/orders',
]);

test('mobile login redirects an authenticated user to an internal path', function (): void {
    $response = $this->get(route('mobile.login', ['redirect' => '/orders']));

    $response->assertRedirect(url('/orders'));
});

test('mobile login only follows a path of this server', function (string $redirect): void {
    $this->get(route('mobile.login', ['redirect' => $redirect]))
        ->assertRedirect(route('dashboard', absolute: false));

    auth()->logout();

    $this->get(route('mobile.login', ['redirect' => $redirect]))
        ->assertRedirect(route('dashboard', absolute: false))
        ->assertSessionMissing('url.intended');
})->with([
    'without a leading slash' => 'orders',
    'full address' => fn () => url('/orders'),
    'backslash' => '/orders\1',
    'line break' => "/orders\n1",
    'invalid encoding' => "/orders\xFF",
    'empty path segments' => '/.//orders/1',
    'mobile login itself' => '/login-mobile?platform=ios',
    'mobile login itself, encoded' => '/login%2Dmobile',
]);

test('mobile login keeps the query and fragment of the path', function (string $redirect): void {
    $this->get(route('mobile.login', ['redirect' => $redirect]))
        ->assertRedirect(url($redirect));

    auth()->logout();

    $this->get(route('mobile.login', ['redirect' => $redirect]))
        ->assertRedirect(route('login'))
        ->assertSessionHas('url.intended', url($redirect));
})->with([
    '/',
    '/orders/1?tab=order.comments#comment-5',
    '/tickets/7?search=login-mobile&back=https://example.com/a',
    '/mobile/share-target',
]);
