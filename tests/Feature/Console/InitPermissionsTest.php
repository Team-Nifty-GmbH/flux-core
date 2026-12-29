<?php

use FluxErp\Console\Commands\Init\InitPermissions;
use FluxErp\Models\Permission;
use FluxErp\Models\Role;
use FluxErp\Notifications\NewActionPermissionsNotification;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;

test('creates a permission for every action, model, route, widget, tab and print view', function (): void {
    Artisan::call(InitPermissions::class);

    $permissions = Permission::query()->get(['name', 'guard_name']);
    $prefixed = ['action', 'model', 'print', 'tab', 'widget'];
    $prefixes = $permissions->pluck('name')->map(fn (string $name): string => strtok($name, '.'))->unique();

    expect($prefixes->intersect($prefixed)->sort()->values()->all())->toBe($prefixed)
        ->and($prefixes->diff($prefixed)->all())->not->toBe([])
        ->and($permissions->pluck('guard_name')->unique()->sort()->values()->all())->toBe(['sanctum', 'token', 'web'])
        ->and($permissions->where('name', 'action.order.create')->pluck('guard_name')->sort()->values()->all())
        ->toBe(['sanctum', 'token', 'web'])
        ->and($permissions->pluck('name'))->toContain('model.order.get');
});

test('running it twice changes nothing', function (): void {
    Artisan::call(InitPermissions::class);
    $first = Permission::query()->orderBy('guard_name')->orderBy('name')->get(['name', 'guard_name'])->toArray();

    Artisan::call(InitPermissions::class);
    $second = Permission::query()->orderBy('guard_name')->orderBy('name')->get(['name', 'guard_name'])->toArray();

    expect($first)->toBe($second);
});

test('does not reload the permission table once per permission', function (): void {
    $reads = 0;

    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (str_contains($query->sql, 'from `permissions`')) {
            $reads++;
        }
    });

    Artisan::call(InitPermissions::class);

    expect($reads)->toBeLessThan(50)
        ->and(Permission::query()->count())->toBeGreaterThan(1000);
});

test('lists newly created action permissions and notifies super admins once', function (): void {
    Artisan::call(InitPermissions::class);

    Permission::query()->where('name', 'action.order.create')->delete();
    $role = Role::query()->create(['name' => 'Sales', 'guard_name' => 'web']);
    $this->user->assignRole(Role::findByName('Super Admin', 'web'));
    Notification::fake();

    Artisan::call(InitPermissions::class);

    expect(Artisan::output())->toContain('action.order.create')
        ->and($role->refresh()->hasPermissionTo('action.order.create'))->toBeFalse();

    Notification::assertSentToTimes($this->user, NewActionPermissionsNotification::class, 1);
    Notification::assertSentTo(
        $this->user,
        NewActionPermissionsNotification::class,
        fn (NewActionPermissionsNotification $notification): bool => substr_count(
            $notification->toArray($this->user)['description'],
            'action.order.create'
        ) === 1
    );
    Notification::assertSentTo(
        $this->user,
        NewActionPermissionsNotification::class,
        fn (NewActionPermissionsNotification $notification, array $channels): bool => $channels === [
            DatabaseChannel::class,
        ]
    );
});

test('does not notify when no action permission is new', function (): void {
    Artisan::call(InitPermissions::class);
    $this->user->assignRole(Role::findByName('Super Admin', 'web'));
    Notification::fake();

    Artisan::call(InitPermissions::class);

    Notification::assertNothingSent();
});

test('does not notify on a fresh install', function (): void {
    $this->user->assignRole(Role::findOrCreate('Super Admin', 'web'));
    Notification::fake();

    expect(Artisan::call(InitPermissions::class))->toBe(0);

    Notification::assertNothingSent();
});

test('init:permissions tells package routes from core routes behind a symlinked vendor', function (): void {
    $files = app(Filesystem::class);
    $site = realpath(sys_get_temp_dir()) . '/' . uniqid('staged-deploy-');
    $release = $site . '/.vendor-20261223003217';
    $classes = [
        'PackagePage' . uniqid() => $release . '/team-nifty-gmbh/some-package',
        'CorePage' . uniqid() => $release . '/team-nifty-gmbh/flux-erp',
    ];
    [$package, $core] = array_keys($classes);

    foreach ($classes as $class => $directory) {
        $files->ensureDirectoryExists($directory);
        $files->put(
            $directory . '/' . $class . '.php',
            '<?php class ' . $class . ' { public function __invoke() {} }'
        );
        require $directory . '/' . $class . '.php';
    }
    symlink($release, $site . '/vendor');

    Route::middleware(['web', 'auth:web'])->group(function () use ($package, $core): void {
        Route::get('/staged/personal', $package);
        Route::get('/staged/guarded', $package)->middleware('permission');
        Route::get('/staged/core', $core);
    });
    Permission::findOrCreate('staged.personal.get', 'web');

    $basePath = base_path();
    app()->setBasePath($site);

    try {
        Artisan::call(InitPermissions::class);
    } finally {
        app()->setBasePath($basePath);
        $files->deleteDirectory($site);
    }

    expect(Permission::query()->where('name', 'like', 'staged.%')->pluck('name')->all())
        ->toEqualCanonicalizing(['staged.guarded.get', 'staged.core.get']);
});

test('new read permissions of models excluded from the search are not granted to roles', function (): void {
    $role = Role::query()->create(['name' => 'Sales', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate('model.payroll_run_line.get', 'web'));

    Artisan::call(InitPermissions::class);

    $granted = $role->permissions()->pluck('name');

    expect($granted)->toContain('model.order.get')
        ->and($granted)->not->toContain('model.salary_component.get')
        ->and($granted)->not->toContain('model.payroll_run.get')
        ->and($granted)->not->toContain('model.payroll_run_absence.get')
        ->and($granted)->not->toContain('model.device_token.get')
        // What a role already holds stays
        ->and($granted)->toContain('model.payroll_run_line.get')
        ->and(Permission::query()->where('name', 'model.payroll_run.get')->pluck('guard_name')->all())
        ->toEqualCanonicalizing(['web', 'token']);
});
