<?php

use Illuminate\Support\Facades\Auth;

function requestWithExpiringToken(object $test, ?DateTimeInterface $expiresAt): Illuminate\Testing\TestResponse
{
    $plainTextToken = $test->user->createToken('expiring', ['user'], $expiresAt)->plainTextToken;

    Auth::forgetGuards();

    return $test->withToken($plainTextToken)
        ->getJson('/api/auth/token/validate');
}

test('a personal access token is refused after its expires_at', function (): void {
    requestWithExpiringToken($this, now()->subMinute())->assertUnauthorized();
});

test('a personal access token is accepted before its expires_at', function (): void {
    requestWithExpiringToken($this, now()->addHour())->assertOk();
});

test('a personal access token without expires_at is accepted', function (): void {
    requestWithExpiringToken($this, null)->assertOk();
});
