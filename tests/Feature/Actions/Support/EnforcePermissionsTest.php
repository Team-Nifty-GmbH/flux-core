<?php

use FluxErp\Actions\Contact\CreateContact;
use FluxErp\Actions\Contact\UpdateContact;
use FluxErp\Actions\FluxAction;
use FluxErp\Models\Permission;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\PermissionRegistrar;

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
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(FluxAction::enforcePermissions(fn (): bool => CreateContact::canPerformAction(false)))->toBeFalse()
        ->and(fn () => FluxAction::enforcePermissions(fn (): bool => CreateContact::canPerformAction()))
        ->toThrow(UnauthorizedException::class);
});

test('a permission that does not exist stays allowed for a user, as in a request', function (): void {
    Permission::query()->where('name', 'action.' . CreateContact::name())->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(FluxAction::enforcePermissions(fn (): bool => CreateContact::canPerformAction(false)))->toBeTrue();
});

test('an action with its own check can read whether permissions are enforced', function (): void {
    $action = new class() extends FluxAction
    {
        public static function models(): array
        {
            return [];
        }

        public static function canPerformAction(bool $throwException = true): bool
        {
            return ! self::enforcesPermissions();
        }

        public function performAction(): mixed
        {
            return null;
        }
    };

    expect($action::canPerformAction())->toBeTrue()
        ->and(FluxAction::enforcePermissions(fn (): bool => $action::canPerformAction()))->toBeFalse()
        ->and($action::canPerformAction())->toBeTrue();
});
