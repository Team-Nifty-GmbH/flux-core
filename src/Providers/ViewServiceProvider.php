<?php

namespace FluxErp\Providers;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use FluxErp\Mechanisms\FrontendAssets\FrontendAssets;
use FluxErp\Mechanisms\FrontendAssets\SupportAutoInjectedAssets;
use FluxErp\View\Components\Icon;
use FluxErp\View\Layouts\App;
use FluxErp\View\Layouts\Printing;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use TallStackUi\Facades\TallStackUi;
use TallStackUi\Support\Blade\ComponentPrefix;

class ViewServiceProvider extends ServiceProvider
{
    public static function getRealPackageAssetPath(string $path, string $packageName): string
    {
        $path = ltrim($path, '/');
        $relativePath = ltrim(
            substr(
                str_replace(DIRECTORY_SEPARATOR, '/', realpath(InstalledVersions::getInstallPath($packageName))),
                strlen(realpath(array_keys(ClassLoader::getRegisteredLoaders())[0] . '/../'))
            ) . '/',
            '/'
        );

        return $relativePath . $path;
    }

    public function boot(): void
    {
        Vite::useAggressivePrefetching();

        $this->customizeTallstackUi();

        $this->registerViews();

        $this->bootBladeDirectives();

        $this->bootFrontendAssets();
    }

    public function register(): void
    {
        $this->app->singleton(FrontendAssets::class);
        $this->app->singleton(SupportAutoInjectedAssets::class);
    }

    protected function bootFrontendAssets(): void
    {
        $frontendAssets = app(FrontendAssets::class);
        $frontendAssets->boot();

        $this->registerPackageAssets($frontendAssets);

        if (! $this->app->runningInConsole() || $this->app->runningUnitTests()) {
            app(SupportAutoInjectedAssets::class)->boot();
        }
    }

    protected function registerPackageAssets(FrontendAssets $frontendAssets): void
    {
        $tallDatatablesDistPath = dirname((new ReflectionClass(\TeamNiftyGmbH\DataTable\DataTableServiceProvider::class))->getFileName(), 2) . '/dist/build';

        if (is_dir($tallDatatablesDistPath)) {
            $frontendAssets->registerManifest('tall-datatables', $tallDatatablesDistPath, [
                'resources/js/tall-datatables.js',
            ]);
        }
    }

    protected function bootBladeDirectives(): void
    {
        Blade::if('canAction', function (string $action) {
            return resolve_static($action, 'canPerformAction', [false]);
        });
    }

    protected function customizeTallstackUi(): void
    {
        TallStackUi::customize()
            ->avatar()
            ->block('wrapper.class', 'inline-flex shrink-0 items-center justify-center overflow-hidden bg-secondary-200! dark:bg-secondary-600!');

        TallStackUi::customize()
            ->form('range')
            ->block('input.base', 'dark:bg-dark-600 w-full cursor-pointer appearance-none rounded-lg bg-gray-200 transition')
            ->block('dual.track.base', 'dark:bg-dark-600 absolute inset-x-0 top-1/2 -translate-y-1/2 rounded-lg bg-gray-200');

        TallStackUi::customize()
            ->form('toggle')
            ->block('background.class', 'bg-gray-200 dark:bg-dark-600 block cursor-pointer rounded-full group-focus:ring-0 group-focus:ring-offset-0 peer-focus:ring-0 peer-focus:ring-offset-0');

        TallStackUi::customize()
            ->dropdown()
            ->block('wrapper.second', 'relative inline-block text-left w-full');
        TallStackUi::customize()
            ->dropdown('items')
            ->block('item')
            ->replace('whitespace-nowrap', 'whitespace-normal');
        TallStackUi::customize()
            ->scope('calendar')
            ->dropdown()
            ->block('wrapper.second', 'relative inline-block text-left w-full')
            ->block('floating.widths.md', 'w-full');

        TallStackUi::customize()
            ->badge()
            ->block('wrapper.class', 'outline-hidden inline-flex items-center border px-2 py-0.5');
        TallStackUi::customize()
            ->button()
            ->block('wrapper.sizes.md', 'text-sm px-4 py-2');
        TallStackUi::customize()
            ->form('label')
            ->block('text', 'block text-sm font-medium text-gray-700 dark:text-gray-400');

        TallStackUi::customize()
            ->card('min-h-full')
            ->block('wrapper.first', 'flex justify-center gap-4 w-full min-h-full');

        TallStackUi::customize()
            ->card()
            ->block('header.wrapper.border', 'dark:border-b-dark-600 border-b border-gray-100 p-2')
            ->block('header.text.size', 'text-sm font-medium w-full');

        TallStackUi::customize()
            ->slide('notifications')
            ->block('body', 'soft-scrollbar dark:text-dark-300 grow overflow-y-auto rounded-b-xl text-gray-700');

        TallStackUi::customize()
            ->toast()
            ->block('buttons.wrapper.second', 'flex min-h-full flex-col justify-between')
            ->block('buttons.close.wrapper', 'ml-2 flex shrink-0');

        TallStackUi::customize()
            ->card('w-auto')
            ->block('wrapper.first', 'flex justify-center gap-4 w-auto');
        TallStackUi::customize()
            ->card()
            ->block('wrapper.first', 'flex justify-center gap-4 w-full');

        TallStackUi::customize()
            ->toast('relative')
            ->block('wrapper.first', 'pointer-events-none inset-0 flex flex-col items-end justify-end gap-y-2 px-4 py-4 [body>&]:hidden')
            ->block('wrapper.third', 'dark:bg-dark-700 pointer-events-auto w-full w-full overflow-hidden rounded-xl bg-white shadow-lg ring-1 ring-black ring-opacity-5')
            ->block('buttons.wrapper.second', 'flex min-h-full flex-col justify-between')
            ->block('buttons.close.wrapper', 'ml-2 flex shrink-0');

        TallStackUi::customize()
            ->layout('header')
            ->block('wrapper.base', 'dark:bg-dark-700 dark:border-dark-600 sticky top-0 z-10 flex shrink-0 items-center gap-x-4 border-b border-gray-200 bg-white px-4 shadow-xs sm:gap-x-6 sm:px-6 lg:px-8 tsui-scrollbar-bleed');

        TallStackUi::customize()
            ->modal('fullscreen')
            ->block('wrapper.fourth', 'dark:bg-dark-700 relative flex h-screen w-full transform flex-col overflow-hidden rounded-xl bg-white text-left shadow-xl transition-all')
            ->block('body', 'dark:text-dark-300 min-h-0 flex-1 rounded-b-xl py-5 text-gray-700 px-4');

        TallStackUi::customize()
            ->modal('headless')
            ->block('body', 'dark:text-dark-300 grow text-gray-700');
    }

    protected function registerViews(): void
    {
        config(['view.paths' => array_merge(config('view.paths', []), [__DIR__ . '/../../resources/error-views'])]);
        View::prependNamespace('passkeys', __DIR__ . '/../../resources/views/vendor/passkeys');

        $this->app->booted(function (): void {
            Blade::component(Icon::class, app(ComponentPrefix::class)->add('icon'));

            Blade::directive('persist', fn (string $expression): string => '<?php app("livewire")->forceAssetInjection(); ?>'
                . '<div x-persist="<?php echo e(' . $expression . '); ?>">'
                . '<?php if (! in_array(' . $expression . ", explode(',', request()->header('X-Flux-Persisted', '')), true)): ?>");

            Blade::directive('endpersist', fn (): string => '<?php endif; ?></div>');
        });

        Blade::component(App::class, 'flux::layouts.app');
        Blade::component(Printing::class, 'flux::layouts.print');
        config([
            'livewire.layout' => App::class,
            'livewire.component_layout' => App::class,
        ]);

        // Register Printing views as blade components
        $views[] = __DIR__ . '/../../resources/views/printing';
        $this->loadViewsFrom($views, 'print');
    }
}
