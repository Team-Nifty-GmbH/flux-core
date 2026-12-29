<?php

use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Models\Currency;
use FluxErp\Models\Language;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use FluxErp\Models\VatRate;
use FluxErp\Settings\AccountingSettings;
use FluxErp\Settings\CoreSettings;
use FluxErp\Settings\SecuritySettings;
use FluxErp\Tests\BrowserTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Pest\Browser\Api\ArrayablePendingAwaitablePage;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Api\PendingAwaitablePage;
use Pest\Browser\Playwright\Playwright;

if ($auditLocale = env('TRANSLATION_AUDIT_LOCALE')) {
    require_once __DIR__ . '/Support/TranslationAuditCollector.php';
    FluxErp\Tests\Support\TranslationAuditCollector::boot($auditLocale);

    pest()->beforeEach(function () use ($auditLocale): void {
        app()->setLocale($auditLocale);
        app('translator')->handleMissingKeysUsing(function (string $key): void {
            FluxErp\Tests\Support\TranslationAuditCollector::record($key);
        });
    });
}

pest()
    ->beforeEach(function (): void {
        /** @var $this FluxErp\Tests\TestCase */
        // Booting the app caches the default models. After a test that alters tables, its rows are still there
        // at boot and gone once the database is refreshed, so the cached defaults would point to nothing.
        Cache::memo()->flush();

        config([
            'app.debug' => true,
        ]);

        CoreSettings::fake([
            'install_done' => false,
            'customer_comment_models' => [],
            'dashboard_time_frame' => TimeFrameEnum::ThisMonth,
            'license_key' => null,
            'formal_salutation' => false,
            'move_media_to_private_disk' => true,
            'notification_popups' => true,
            'show_work_time_corrections' => false,
        ]);

        AccountingSettings::fake([
            'auto_accept_secure_transaction_matches' => false,
            'auto_send_payment_advice' => false,
            'auto_send_reminders' => false,
            'clearing_ledger_account_id' => null,
        ]);

        SecuritySettings::fake([
            'force_two_factor' => false,
            'magic_login_links_enabled' => true,
        ]);

        PriceList::default() ?? PriceList::factory()->create([
            'is_default' => true,
        ]);

        $this->dbTenant = Tenant::default() ?? Tenant::factory()->create([
            'is_default' => true,
            'is_active' => true,
        ]);

        $this->defaultLanguage = Language::default() ?? tap(
            Language::query()->firstOrCreate(
                ['language_code' => 'en'],
                Language::factory()->make(['language_code' => 'en'])->toArray()
            ),
            fn (Language $language) => $language->update(['is_default' => true])
        );

        VatRate::default() ?? VatRate::factory()->create([
            'is_default' => true,
        ]);

        PaymentType::default() ?? PaymentType::factory()
            ->hasAttached($this->dbTenant, relationship: 'tenants')
            ->create([
                'is_active' => true,
                'is_default' => true,
                'is_sales' => true,
            ]);

        Currency::default() ?? Currency::factory()->create([
            'iso' => 'XXX',
            'is_default' => true,
        ]);

        $this->user = User::factory()
            ->create([
                'is_active' => true,
                'language_id' => $this->defaultLanguage->getKey(),
            ]);

        if (! auth()->user()) {
            $this->be($this->user, 'web');
        }
    });

pest()
    ->extend(FluxErp\Tests\TestCase::class)
    ->beforeEach(function (): void {
        $this->withoutVite();
    })
    ->in('Livewire', 'Feature', 'Unit');

pest()
    ->extend(BrowserTestCase::class)
    ->beforeAll(function (): void {
        $browsersPath = dirname(__DIR__) . '/node_modules/playwright-core/.local-browsers';
        if (! getenv('PLAYWRIGHT_BROWSERS_PATH') && is_dir($browsersPath)) {
            putenv('PLAYWRIGHT_BROWSERS_PATH=' . $browsersPath);
            $_ENV['PLAYWRIGHT_BROWSERS_PATH'] = $browsersPath;
            $_SERVER['PLAYWRIGHT_BROWSERS_PATH'] = $browsersPath;
        }

        BrowserTestCase::installAssets();
    })
    ->beforeEach(function (): void {
        // Heavy pages pay the blade compilation penalty on their first visit in each
        // parallel worker, which intermittently exceeds the plugin's 5s default under
        // CI load (CommentsTest flaked on roughly every other pull request run).
        Playwright::setTimeout(15000);
    })
    ->in('Browser');

/*
|--------------------------------------------------------------------------
| Helper Functions
|--------------------------------------------------------------------------
*/
function visitLivewire(string $component, array $options = []): ArrayablePendingAwaitablePage|PendingAwaitablePage
{
    Route::get($uri = '/livewire-test/' . uniqid(), $component);

    return visit($uri, $options);
}

/**
 * Wait for a DataTable to render at least one row.
 */
function waitForDataTable(PendingAwaitablePage|AwaitableWebpage $page): PendingAwaitablePage|AwaitableWebpage
{
    $page->script(<<<'JS'
        () => new Promise((resolve, reject) => {
            const timeout = setTimeout(() => reject(new Error('DataTable did not render')), 10000);
            const check = () => {
                if (document.querySelectorAll('tbody tr').length > 0) {
                    clearTimeout(timeout);
                    resolve();
                } else {
                    setTimeout(check, 200);
                }
            };
            check();
        })
    JS);

    return $page;
}

/**
 * Click a tab whose text matches one of the provided labels.
 */
function clickTab(PendingAwaitablePage|AwaitableWebpage $page, string ...$labels): PendingAwaitablePage|AwaitableWebpage
{
    $labelsJson = json_encode($labels);

    $page->script(<<<JS
        () => {
            const labels = {$labelsJson};
            const tabs = document.querySelectorAll('[wire\\\\:click*="tab"]');
            for (const tab of tabs) {
                for (const label of labels) {
                    if (tab.textContent?.includes(label)) {
                        tab.click();
                        return;
                    }
                }
            }
        }
    JS);

    return $page;
}

/**
 * Click a create/new button on the page.
 */
function clickCreateButton(PendingAwaitablePage|AwaitableWebpage $page): PendingAwaitablePage|AwaitableWebpage
{
    $page->script(<<<'JS'
        () => {
            const btn = Array.from(document.querySelectorAll('button, a'))
                .find(b => {
                    const text = b.textContent?.trim();
                    return text?.includes('Create') || text?.includes('Neu') || text?.includes('New');
                });
            if (btn) btn.click();
        }
    JS);

    return $page;
}

/**
 * Wait for an element to appear in the DOM and be visible.
 */
function waitForElement(PendingAwaitablePage|AwaitableWebpage $page, string $selector, int $timeout = 5000): PendingAwaitablePage|AwaitableWebpage
{
    $page->script(<<<JS
        () => new Promise((resolve, reject) => {
            const timeout = setTimeout(() => reject(new Error('Element not found: {$selector}')), {$timeout});
            const check = () => {
                const el = document.querySelector('{$selector}');
                if (el && el.offsetParent !== null) {
                    clearTimeout(timeout);
                    resolve();
                } else {
                    setTimeout(check, 200);
                }
            };
            check();
        })
    JS);

    return $page;
}

/**
 * Wait until a JavaScript condition (an arrow function returning truthy/falsy)
 * resolves to a truthy value. Use this instead of fixed `wait(N)` calls so
 * tests don't sleep longer than necessary and don't flake on slower runs.
 */
function waitForCondition(PendingAwaitablePage|AwaitableWebpage $page, string $condition, int $timeout = 5000): PendingAwaitablePage|AwaitableWebpage
{
    $page->script(<<<JS
        () => new Promise((resolve, reject) => {
            const condition = {$condition};
            const deadline = Date.now() + {$timeout};
            const check = () => {
                try {
                    if (condition()) return resolve();
                } catch (e) { /* keep retrying until deadline */ }
                if (Date.now() > deadline) {
                    return reject(new Error('Condition did not become truthy within {$timeout}ms'));
                }
                setTimeout(check, 100);
            };
            check();
        })
    JS);

    return $page;
}

function createPaymentRunOrder(
    FluxErp\Enums\OrderTypeEnum|FluxErp\Models\OrderType $orderType = FluxErp\Enums\OrderTypeEnum::Purchase,
    ?string $balance = null,
    array $attributes = []
): FluxErp\Models\Order {
    $contactId = data_get($attributes, 'contact_id') ?? FluxErp\Models\Contact::factory()->create()->getKey();

    $order = FluxErp\Models\Order::factory()->create(array_merge([
        'tenant_id' => Tenant::default()->getKey(),
        'language_id' => Language::default()->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'address_invoice_id' => FluxErp\Models\Address::factory()
            ->create(['contact_id' => $contactId, 'is_main_address' => true])
            ->getKey(),
        'payment_type_id' => PaymentType::factory()
            ->hasAttached(Tenant::default(), relationship: 'tenants')
            ->create(['is_direct_debit' => false, 'requires_manual_transfer' => true])
            ->getKey(),
        'order_type_id' => $orderType instanceof FluxErp\Models\OrderType
            ? $orderType->getKey()
            : FluxErp\Models\OrderType::factory()
                ->create(['order_type_enum' => $orderType, 'is_active' => true, 'is_hidden' => false])
                ->getKey(),
    ], $attributes, ['contact_id' => $contactId]));

    $order->update(array_filter([
        'invoice_number' => data_get($attributes, 'invoice_number') ?? 'INV-' . $order->getKey(),
        'balance' => $balance,
        'total_gross_price' => $balance,
    ], fn ($value) => $value !== null));

    return $order->fresh();
}

/**
 * Create an order of the given type that a schedule runs on, for the recurring forecast widgets.
 */
function makeForecastOrder(
    FluxErp\Enums\OrderTypeEnum $orderTypeEnum,
    string $totalNetPrice,
    string $cronExpression = '0 0 15 * *',
    array $scheduleAttributes = []
): FluxErp\Models\Order {
    $tenant = Tenant::default();

    $orderType = FluxErp\Models\OrderType::factory()
        ->hasAttached($tenant, relationship: 'tenants')
        ->create([
            'order_type_enum' => $orderTypeEnum,
            'is_active' => true,
        ]);

    $contact = FluxErp\Models\Contact::factory()
        ->hasAttached($tenant, relationship: 'tenants')
        ->create();

    $order = FluxErp\Models\Order::factory()->create([
        'tenant_id' => $tenant->getKey(),
        'contact_id' => $contact->getKey(),
        'address_invoice_id' => FluxErp\Models\Address::factory()->create([
            'contact_id' => $contact->getKey(),
            'is_main_address' => true,
        ])->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'order_type_id' => $orderType->getKey(),
        'total_net_price' => $totalNetPrice,
    ]);

    $schedule = FluxErp\Models\Schedule::create(array_merge([
        'uuid' => Illuminate\Support\Str::uuid(),
        'name' => 'ProcessSubscriptionOrder',
        'class' => FluxErp\Invokable\ProcessSubscriptionOrder::class,
        'type' => FluxErp\Enums\RepeatableTypeEnum::Invokable,
        'cron' => [
            'methods' => ['basic' => 'monthlyOn', 'dayConstraint' => null, 'timeConstraint' => null],
            'parameters' => ['basic' => [15, '00:00'], 'dayConstraint' => [], 'timeConstraint' => []],
        ],
        'cron_expression' => $cronExpression,
        'is_active' => true,
        'parameters' => ['orderId' => $order->getKey()],
    ], $scheduleAttributes));

    $order->schedules()->attach($schedule->getKey());

    return $order;
}

class CountingPermissionRegistrar extends Spatie\Permission\PermissionRegistrar
{
    public static int $scans = 0;

    public function getPermissions(array $params = [], bool $onlyOne = false): Illuminate\Database\Eloquent\Collection
    {
        static::$scans++;

        return parent::getPermissions($params, $onlyOne);
    }
}

function countRegistrarScans(callable $callback): int
{
    app()->forgetInstance(Spatie\Permission\PermissionRegistrar::class);
    app()->singleton(
        Spatie\Permission\PermissionRegistrar::class,
        fn ($app) => new CountingPermissionRegistrar($app->make(Illuminate\Cache\CacheManager::class))
    );

    CountingPermissionRegistrar::$scans = 0;
    $callback();

    return CountingPermissionRegistrar::$scans;
}

function grantModelPermissions(FluxErp\Models\FluxAuthenticatable $user, string $guard = 'web'): void
{
    $user->givePermissionTo(
        collect(Illuminate\Database\Eloquent\Relations\Relation::morphMap())
            ->filter(fn (string $class): bool => in_array(
                FluxErp\Traits\Model\HasModelPermission::class,
                class_uses_recursive($class)
            ))
            ->keys()
            ->map(fn (string $alias): FluxErp\Models\Permission => FluxErp\Models\Permission::findOrCreate(
                'model.' . $alias . '.get',
                $guard
            ))
    );
}

/**
 * Stores media on a disk without local paths, like S3: path() only returns the object key.
 */
function useRemoteMediaDisk(): void
{
    Illuminate\Support\Facades\Storage::extend('remote', function ($app, array $config) {
        $adapter = new League\Flysystem\Local\LocalFilesystemAdapter($config['root']);

        return new class(new League\Flysystem\Filesystem($adapter), $adapter, $config) extends Illuminate\Filesystem\FilesystemAdapter
        {
            public function path($path): string
            {
                return $path;
            }
        };
    });

    config([
        'filesystems.disks.remote' => [
            'driver' => 'remote',
            'root' => sys_get_temp_dir() . '/flux-remote-disk-' . getmypid(),
        ],
        'media-library.disk_name' => 'remote',
    ]);
}
