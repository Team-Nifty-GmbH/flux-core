<?php

namespace FluxErp;

use FluxErp\Actions\Passkey\StorePasskeyAction;
use FluxErp\Assets\AssetManager;
use FluxErp\Console\Commands\SettingsClearCacheCommand;
use FluxErp\Facades\ProductType;
use FluxErp\Helpers\Composer;
use FluxErp\Helpers\Livewire\Features\SupportFormObjects;
use FluxErp\Helpers\MediaLibraryDownloader;
use FluxErp\Http\Controllers\AuthenticateUsingPasskeyController;
use FluxErp\Http\Middleware\AuthContextMiddleware;
use FluxErp\Http\Middleware\AuthenticatedUserMediaOrSignature;
use FluxErp\Http\Middleware\EnsureTwoFactorSetup;
use FluxErp\Http\Middleware\Localization;
use FluxErp\Http\Middleware\Permissions;
use FluxErp\Http\Middleware\SanitizeSocketId;
use FluxErp\Http\Middleware\SetJobAuthenticatedUserMiddleware;
use FluxErp\Jobs\PerformConversionsJob;
use FluxErp\Livewire\Product\Product;
use FluxErp\Mail\ImapHeaderDecoder;
use FluxErp\Mail\MailDriverManager;
use FluxErp\Models\Activity;
use FluxErp\Models\Currency;
use FluxErp\Models\Media;
use FluxErp\Models\Notification;
use FluxErp\Models\Permission;
use FluxErp\Models\Role;
use FluxErp\Models\Scopes\PayrollRunMediaScope;
use FluxErp\Models\User;
use FluxErp\Observers\MediaObserver;
use FluxErp\Providers\ActionServiceProvider;
use FluxErp\Providers\AuthServiceProvider;
use FluxErp\Providers\BindingServiceProvider;
use FluxErp\Providers\BroadcastServiceProvider;
use FluxErp\Providers\ComponentServiceProvider;
use FluxErp\Providers\EditorServiceProvider;
use FluxErp\Providers\EventServiceProvider;
use FluxErp\Providers\MacroServiceProvider;
use FluxErp\Providers\MentionableTypeServiceProvider;
use FluxErp\Providers\MenuServiceProvider;
use FluxErp\Providers\MorphMapServiceProvider;
use FluxErp\Providers\RepeatableServiceProvider;
use FluxErp\Providers\SanctumServiceProvider;
use FluxErp\Providers\SettingsServiceProvider;
use FluxErp\Providers\TestServiceProvider;
use FluxErp\Providers\ViewServiceProvider;
use FluxErp\Providers\WidgetServiceProvider;
use FluxErp\Support\Auth\RoleTemplateManager;
use FluxErp\Support\Bus\Dispatcher as FluxDispatcher;
use FluxErp\Support\Container\ProductTypeManager;
use FluxErp\Support\Database\WebSelectTimeLimit;
use FluxErp\Support\Flare\CensoringSender;
use FluxErp\Support\Flare\CensorPersonalData;
use FluxErp\Support\MediaLibrary\ImageGenerators\Image as ImageGenerator;
use FluxErp\Support\MediaLibrary\ImageGenerators\Pdf as PdfGenerator;
use FluxErp\Support\Payroll\PayrollTargetManager;
use GuzzleHttp\Client;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Bus\Dispatcher;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Queue\Factory as QueueFactoryContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Exceptions\RegisterErrorViewPaths;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Number;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Laravel\Scout\Scout;
use Livewire\Features\SupportFileUploads\MissingFileUploadsTraitException;
use Meilisearch\Client as MeilisearchClient;
use Spatie\FlareClient\Senders\Sender;
use Spatie\LaravelIgnition\FlareMiddleware\AddQueries;
use Spatie\LaravelPasskeys\Http\Controllers\AuthenticateUsingPasskeyController as BaseAuthenticateUsingPasskeyController;
use Spatie\MediaLibrary\Conversions\ImageGenerators\Image as BaseImageGenerator;
use Spatie\MediaLibrary\Conversions\ImageGenerators\Pdf as BasePdfGenerator;
use Spatie\MediaLibrary\Conversions\ImageGenerators\Svg as BaseSvgGenerator;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Throwable;

class FluxServiceProvider extends ServiceProvider
{
    public static bool $registerApiRoutes = true;

    public static bool $registerFluxRoutes = true;

    public function boot(): void
    {
        $this->updateAuthUserProvider();

        Model::automaticallyEagerLoadRelationships();

        $this->app->booted(function (): void {
            try {
                if ($iso = resolve_static(Currency::class, 'default')?->iso) {
                    Number::useCurrency($iso);
                }
            } catch (Throwable) {
            }

            $this->applyMailSettings();
        });
        Number::useLocale(app()->getLocale());

        bcscale(9);
        $this->bootMiddleware();
        $this->bootCommands();
        $this->bootExceptionHandling();

        if ($this->app->runningInConsole()) {
            $this->optimizes('flux:optimize', 'flux:optimize-clear', 'flux');
            // By class: a flux-commands.php cached by an older version does not register the command yet.
            $this->optimizes('settings:discover', SettingsClearCacheCommand::class, 'flux-settings');
        }

        $this->bootRoutes();
        $this->bootMeilisearchClient();
        $this->bootWebSelectTimeLimit();
        $this->bootSchedule();

        resolve_static(
            Media::class,
            'addGlobalScope',
            ['scope' => app(PayrollRunMediaScope::class)]
        );

        ProductType::register(
            name: 'product',
            class: Product::class,
            default: true
        );
    }

    public function register(): void
    {
        if ($this->app->runningInConsole()) {
            $this->offerPublishing();
        }

        $this->loadMigrationsFrom([
            __DIR__ . '/../database/migrations',
            __DIR__ . '/../database/settings',
        ]);

        $this->loadTranslationsFrom(__DIR__ . '/../lang');
        $this->loadTranslationsFrom(base_path('lang'));
        $this->loadJsonTranslationsFrom(__DIR__ . '/../lang');
        $this->loadJsonTranslationsFrom(base_path('lang'));
        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'flux');
        $this->registerConfig();
        $this->registerExtensions();
        $this->app->booting(fn () => $this->censorFlareReports());
        $this->app->extend(Sender::class, fn (Sender $sender) => app(CensoringSender::class, ['sender' => $sender]));

        app('livewire')->componentHook(SupportFormObjects::class);
        $this->app->bind(DatabaseNotification::class, Notification::class);
        $this->app->bind(BaseAuthenticateUsingPasskeyController::class, AuthenticateUsingPasskeyController::class);

        $this->app->singleton(AssetManager::class);
        $this->app->singleton(MailDriverManager::class);
        $this->app->singleton(PayrollTargetManager::class);
        $this->app->singleton(ProductTypeManager::class);
        $this->app->singleton(RoleTemplateManager::class);
        $this->app->singleton(WebSelectTimeLimit::class);

        // Register core providers in correct order
        $this->app->register(MorphMapServiceProvider::class);
        $this->app->register(BindingServiceProvider::class);
        $this->app->register(EventServiceProvider::class);
        $this->app->register(AuthServiceProvider::class);
        $this->app->register(SanctumServiceProvider::class);
        $this->app->register(ComponentServiceProvider::class);
        $this->app->register(ViewServiceProvider::class);
        $this->app->register(BroadcastServiceProvider::class);
        $this->app->register(MacroServiceProvider::class);

        $this->app->register(ActionServiceProvider::class);
        $this->app->register(MentionableTypeServiceProvider::class);
        $this->app->register(RepeatableServiceProvider::class);
        $this->app->register(WidgetServiceProvider::class);
        $this->app->register(EditorServiceProvider::class);
        $this->app->register(MenuServiceProvider::class);
        $this->app->register(SettingsServiceProvider::class);

        if ($this->app->runningUnitTests()) {
            $this->app->register(TestServiceProvider::class);
        }
    }

    protected function applyMailSettings(): void
    {
        try {
            $settings = app(Settings\MailSettings::class);
            $previousConfig = [];

            if (! is_null($settings->mailer)) {
                $previousConfig['mail.default'] = config('mail.default');
                config()->set('mail.default', $settings->mailer);
            }

            $defaultMailer = config('mail.default');

            $configMap = [
                'host' => "mail.mailers.{$defaultMailer}.host",
                'port' => "mail.mailers.{$defaultMailer}.port",
                'username' => "mail.mailers.{$defaultMailer}.username",
                'password' => "mail.mailers.{$defaultMailer}.password",
                'encryption' => "mail.mailers.{$defaultMailer}.encryption",
                'from_address' => 'mail.from.address',
                'from_name' => 'mail.from.name',
            ];

            foreach ($configMap as $property => $configKey) {
                if (! is_null($settings->{$property})) {
                    $previousConfig[$configKey] = config($configKey);
                    config()->set($configKey, $settings->{$property});
                }
            }
        } catch (Throwable $e) {
            foreach ($previousConfig ?? [] as $configKey => $value) {
                config()->set($configKey, $value);
            }

            report($e);
        }
    }

    protected function bootCommands(): void
    {
        $commands = file_exists($cachePath = $this->app->bootstrapPath('cache/flux-commands.php'))
            ? array_filter(require $cachePath, fn (string $class) => class_exists($class))
            : once(fn () => $this->findCommands());

        $this->commands($commands);
    }

    protected function bootExceptionHandling(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if (! $handler instanceof Handler) {
                return;
            }

            $handler->map(
                MissingFileUploadsTraitException::class,
                fn (MissingFileUploadsTraitException $exception): Throwable => auth()->guest()
                    ? new BadRequestHttpException($exception->getMessage(), $exception)
                    : $exception
            );

            $handler->renderable(
                fn (Throwable $exception, HttpRequest $request): ?Response => ! config('app.debug')
                    && resolve_static(WebSelectTimeLimit::class, 'hasAborted', ['exception' => $exception])
                    ? $this->renderAbortedSelect($request)
                    : null
            );
        });
    }

    protected function bootMeilisearchClient(): void
    {
        if (! class_exists(MeilisearchClient::class)) {
            return;
        }

        // Scout binds the client without an HTTP client, so a dead Meilisearch blocks every request
        // until max_execution_time. This overrides Scout's binding (registered in register()).
        $this->app->singleton(MeilisearchClient::class, fn () => new MeilisearchClient(
            config('scout.meilisearch.host'),
            config('scout.meilisearch.key'),
            new Client(['timeout' => config('flux.meilisearch.timeout')]),
            clientAgents: [sprintf('Meilisearch Laravel Scout (v%s)', Scout::VERSION)],
        ));
    }

    protected function bootMiddleware(): void
    {
        /** @var Kernel $kernel */
        $kernel = $this->app->make(Kernel::class);

        if (! $kernel->hasMiddleware(InvokeDeferredCallbacks::class)) {
            $kernel->prependMiddleware(InvokeDeferredCallbacks::class);
        }

        $kernel->prependMiddlewareToGroup('api', EnsureFrontendRequestsAreStateful::class);

        $kernel->appendMiddlewareToGroup('web', Localization::class);
        $kernel->appendMiddlewareToGroup('web', AuthContextMiddleware::class);
        $kernel->appendMiddlewareToGroup('web', SanitizeSocketId::class);

        $this->app['router']->aliasMiddleware('2fa.setup', EnsureTwoFactorSetup::class);
        $this->app['router']->aliasMiddleware('ability', CheckForAnyAbility::class);
        $this->app['router']->aliasMiddleware('media.signed', AuthenticatedUserMediaOrSignature::class);
        $this->app['router']->aliasMiddleware('localization', Localization::class);
        $this->app['router']->aliasMiddleware('permission', Permissions::class);
        $this->app['router']->aliasMiddleware('role', RoleMiddleware::class);
        $this->app['router']->aliasMiddleware('role_or_permission', RoleOrPermissionMiddleware::class);

        Bus::pipeThrough([app(SetJobAuthenticatedUserMiddleware::class)]);
    }

    protected function bootRoutes(): void
    {
        if (static::$registerFluxRoutes) {
            Authenticate::redirectUsing(fn (HttpRequest $request) => route('login', absolute: false));
        }

        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');

        if (static::$registerApiRoutes) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/api.php');
        }

        if (static::$registerFluxRoutes) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/frontend/web.php');
        }

        if (static::$registerApiRoutes) {
            RateLimiter::for('api', function (HttpRequest $request) {
                return Limit::perMinute(config('flux.rate_limit'))
                    ->by(optional($request->user())->id ?: $request->ip());
            });
        }

        RouteFacade::pattern('id', '[0-9]+');
    }

    protected function bootWebSelectTimeLimit(): void
    {
        $limit = app(WebSelectTimeLimit::class);

        foreach (DB::getConnections() as $connection) {
            $limit->apply($connection);
        }

        Event::listen(
            ConnectionEstablished::class,
            fn (ConnectionEstablished $event) => $limit->apply($event->connection)
        );
        Event::listen([CommandStarting::class, JobProcessing::class], fn () => $limit->exempt());
        Event::listen([CommandFinished::class, JobAttempted::class], fn () => $limit->endExemption());
    }

    protected function censorFlareReports(): void
    {
        // Only when laravel-ignition is installed and has merged its config.
        if (! is_array(config('flare.flare_middleware'))) {
            return;
        }

        // Query bindings hold searched and saved values, stack frame
        // arguments the strings passed between functions.
        config([
            'flare.flare_middleware.' . AddQueries::class . '.report_query_bindings' => false,
            'flare.flare_middleware.' . resolve_static(CensorPersonalData::class, 'class') => [],
            'ignition.with_stack_frame_arguments' => false,
        ]);
    }

    protected function findCommands(): array
    {
        $iterator = Finder::create()
            ->in(flux_path('src/Console/Commands'))
            ->files()
            ->name('*.php')
            ->sortByName();

        $commandClasses = [];

        foreach ($iterator as $file) {
            $classPath = str_replace([__DIR__ . '/', '/'], ['', '\\'], $file->getPathname());
            $classNamespace = '\\FluxErp\\';
            $class = $classNamespace . str_replace('.php', '', $classPath);
            $commandClasses[] = $class;
        }

        return $commandClasses;
    }

    protected function offerPublishing(): void
    {
        $this->publishes([
            __DIR__ . '/../database/migrations' => database_path('migrations'),
        ], 'flux-migrations');
        $this->publishes([
            __DIR__ . '/../database/seeders' => database_path('seeders'),
        ], 'flux-seeders');
        $this->publishes([
            __DIR__ . '/../config/flux.php' => config_path('flux.php'),
        ], 'flux-config');
        $this->publishes([
            __DIR__ . '/../resources/views' => resource_path('views/vendor/flux'),
        ], 'flux-views');
        $this->publishes([
            __DIR__ . '/../lang' => base_path('lang/vendor/team-nifty-gmbh/flux'),
        ], 'flux-translations');
        $this->publishes([
            __DIR__ . '/../dist' => public_path('vendor/team-nifty-gmbh/flux'),
        ], 'flux-assets');
        $this->publishes([
            __DIR__ . '/../docker' => base_path('docker'),
        ], 'flux-docker');
    }

    protected function bootSchedule(): void
    {
        // Does nothing until moving is switched on, then finishes what the queued runs left
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('flux:move-media-to-private-disk')
                ->dailyAt('03:30')
                ->withoutOverlapping(720)
                ->runInBackground();
        });
    }

    protected function renderAbortedSelect(HttpRequest $request): Response
    {
        $message = __('The query took too long and was stopped. Please narrow down your selection and try again.');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        app(RegisterErrorViewPaths::class)();

        return response()->view(
            'flux::errors.query-timeout',
            ['message' => $message],
            Response::HTTP_SERVICE_UNAVAILABLE
        );
    }

    protected function registerConfig(): void
    {
        config([
            'ts-ui.components.toast.1.z-index' => 'z-50',
            'ts-ui.components.toast.1.timeout' => 5,
            'ts-ui.components.dialog.1.z-index' => 'z-40',
            'ts-ui.components.dialog.1.blur' => 'md',
            'ts-ui.components.modal.1.z-index' => 'z-30',
            'ts-ui.components.slide.1.z-index' => 'z-30',
            'permission.register_octane_reset_listener' => true,
        ]);

        $this->booted(function (): void {
            config(['permission.models.role' => resolve_static(Role::class, 'class')]);
            config(['permission.models.permission' => resolve_static(Permission::class, 'class')]);
            config(['permission.display_permission_in_exception' => true]);
            config(['activitylog.activitymodel' => resolve_static(Activity::class, 'class')]);
            config(['media-library.media_downloader' => MediaLibraryDownloader::class]);
            config(['media-library.jobs.perform_conversions' => resolve_static(PerformConversionsJob::class, 'class')]);
            config([
                // SVGs are untrusted markup, never hand them to ImageMagick
                'media-library.image_generators' => array_values(array_map(
                    fn (mixed $generator): mixed => match ($generator) {
                        BaseImageGenerator::class => ImageGenerator::class,
                        BasePdfGenerator::class => PdfGenerator::class,
                        default => $generator,
                    },
                    array_diff(config('media-library.image_generators', []), [BaseSvgGenerator::class])
                )),
            ]);
            config(['two-factor.recovery.enabled' => false]);
            config(['passkeys.models.authenticatable' => resolve_static(User::class, 'class')]);
            config(['passkeys.actions.store_passkey' => resolve_static(StorePasskeyAction::class, 'class')]);
            config(['imap.decoding.decoder.header' => resolve_static(ImapHeaderDecoder::class, 'class')]);

            resolve_static(Media::class, 'class')::observe(MediaObserver::class);

            if (! config('logging.channels.deprecations')) {
                config([
                    'logging.channels.deprecations' => config(
                        'logging.channels.' . (config('logging.deprecations.channel') ?? 'null')
                    ),
                ]);
            }
        });
        $this->mergeConfigFrom(__DIR__ . '/../config/flux.php', 'flux');
        $this->mergeConfigFrom(__DIR__ . '/../config/notifications.php', 'notifications');
        $this->replaceConfigRecursivelyFrom(__DIR__ . '/../config/auth.php', 'auth');
        if (is_null(config('auth.guards.sanctum.provider'))) {
            config()
                ->set(
                    'auth.guards.sanctum.provider',
                    data_get(require __DIR__ . '/../config/auth.php', 'guards.sanctum.provider')
                );
        }

        if (! config()->has('broadcasting.connections.combined')) {
            config()->set('broadcasting.connections.combined', [
                'driver' => 'combined',
                'connections' => config('flux.broadcasting.combined_connections'),
            ]);
        }

        if (! app()->configurationIsCached()) {
            config(['logging' => array_merge_recursive(config('logging'), require __DIR__ . '/../config/logging.php')]);
            config([
                'scout.queue' => config('flux.scout.queue'),
                'scout.after_commit' => true,
            ]);
        }

        // Octane passes octane.caddy.env to FrankenPHP after its own variables, so this wins over
        // --workers and holds when Forge's Octane integration owns the daemon command.
        if ($workers = (int) config('flux.octane.workers')) {
            config(['octane.caddy.env.CADDY_SERVER_WORKER_DIRECTIVE' => 'num ' . $workers]);
        }

        if ($this->app->runningInConsole()) {
            config([
                'tinker.alias' => [
                    'FluxErp\\Models\\',
                    'FluxErp\\Actions\\',
                ],
            ]);
        }
    }

    protected function registerExtensions(): void
    {
        $this->app->extend(
            Dispatcher::class,
            function () {
                return new FluxDispatcher(
                    $this->app,
                    function ($connection = null) {
                        return $this->app[QueueFactoryContract::class]->connection($connection);
                    }
                );
            }
        );

        $this->app->extend(
            'composer',
            function () {
                return $this->app->get(Composer::class);
            }
        );
    }

    protected function updateAuthUserProvider(): void
    {
        $usersProvider = data_get(require __DIR__ . '/../config/auth.php', 'providers.users');
        $usersProvider['model'] = resolve_static(data_get($usersProvider, 'model'), 'class');

        config()
            ->set(
                'auth.providers.users',
                $usersProvider
            );
    }
}
