<?php

use FluxErp\Actions\Contact\CreateContact;
use FluxErp\Actions\Contact\UpdateContact;
use FluxErp\Actions\FluxAction;
use FluxErp\Models\Permission;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Exceptions\UnauthorizedException;

beforeEach(function (): void {
    Auth::login($this->user);

    foreach ([CreateContact::class, UpdateContact::class] as $action) {
        Permission::findOrCreate('action.' . $action::name(), 'web');
    }

    $this->user->givePermissionTo('action.' . UpdateContact::name());

    // outside of the unit test environment the console skips the check
    $this->app['env'] = 'production';
});

afterEach(function (): void {
    $this->app['env'] = 'testing';
});

test('the console does not check action permissions by itself', function (): void {
    expect(app()->runningInConsole())->toBeTrue()
        ->and(app()->runningUnitTests())->toBeFalse()
        ->and(CreateContact::canPerformAction(false))->toBeTrue();
});

test('within the callback the permissions of the user count', function (): void {
    [$create, $update] = FluxAction::enforcePermissions(fn (): array => [
        CreateContact::canPerformAction(false),
        UpdateContact::canPerformAction(false),
    ]);

    expect($create)->toBeFalse()
        ->and($update)->toBeTrue()
        ->and(CreateContact::canPerformAction(false))->toBeTrue();
});

test('an instance check within the callback throws', function (): void {
    FluxAction::enforcePermissions(fn () => CreateContact::make([])->checkPermission());
})->throws(UnauthorizedException::class);

test('it ends with the callback when that throws', function (): void {
    expect(fn () => FluxAction::enforcePermissions(fn () => throw new RuntimeException('failed')))
        ->toThrow(RuntimeException::class, 'failed')
        ->and(CreateContact::canPerformAction(false))->toBeTrue();
});

test('nested callbacks stay enforced until the outer one ends', function (): void {
    $afterInner = CreateContact::enforcePermissions(function (): bool {
        UpdateContact::enforcePermissions(fn (): bool => true);

        return CreateContact::canPerformAction(false);
    });

    expect($afterInner)->toBeFalse()
        ->and(CreateContact::canPerformAction(false))->toBeTrue();
});

test('without a user nothing is allowed within the callback', function (): void {
    Auth::logout();
    Permission::query()->where('name', 'action.' . CreateContact::name())->delete();
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

    expect(FluxAction::enforcePermissions(fn (): bool => CreateContact::canPerformAction(false)))->toBeFalse()
        ->and(fn () => FluxAction::enforcePermissions(fn (): bool => CreateContact::canPerformAction()))
        ->toThrow(UnauthorizedException::class);
});
