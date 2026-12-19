<?php

use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Models\Tenant;
use FluxErp\Traits\Livewire\Widget\IsTimeFrameAwareWidget;
use FluxErp\Traits\Livewire\Widget\Widgetable;
use Illuminate\Support\Facades\Context;
use Livewire\Component;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->otherTenant = Tenant::factory()->create(['is_active' => true]);
    $this->foreignTenant = Tenant::factory()->create(['is_active' => true]);
    $this->user->tenants()->sync([$this->dbTenant->getKey(), $this->otherTenant->getKey()]);
    Context::flush();

    Livewire::component('tenant-count-widget', new class() extends Component
    {
        use Widgetable;

        public static function dashboardComponent(): string
        {
            return Dashboard::class;
        }

        public function render(): string
        {
            return '<div>tenants: {{ implode(",", ' . Tenant::class . '::query()->orderBy("id")->pluck("id")->all()) }}</div>';
        }
    });

    Livewire::component('tenant-count-time-frame-widget', new class() extends Component
    {
        use IsTimeFrameAwareWidget;

        public array $seen = [];

        public static function dashboardComponent(): string
        {
            return Dashboard::class;
        }

        public function render(): string
        {
            return '<div></div>';
        }

        public function calculateByTimeFrame(): void
        {
            $this->seen = Tenant::query()->orderBy('id')->pluck('id')->all();
        }
    });
});

test('the dashboard offers the tenants of the user and all', function (): void {
    $component = Livewire::test(Dashboard::class)
        ->assertSet('params.tenantId', null)
        ->assertSee(__('Tenant'));

    expect(
        collect($component->instance()->tenantOptions)
            ->map(fn (array $option): array => ['id' => $option['id'], 'name' => $option['name']])
            ->all()
    )->toBe([
        ['id' => null, 'name' => __('All')],
        ...collect([$this->dbTenant, $this->otherTenant])
            ->sortBy('name')
            ->map(fn (Tenant $tenant): array => ['id' => $tenant->getKey(), 'name' => $tenant->name])
            ->values()
            ->all(),
    ]);
});

test('the dashboard has no tenant choice for a user with a single tenant', function (): void {
    $this->user->tenants()->sync([$this->dbTenant->getKey()]);
    Context::flush();

    Livewire::test(Dashboard::class)
        ->assertDontSee(__('Tenant'));
});

test('a widget shows the chosen tenant only', function (): void {
    Livewire::test('tenant-count-widget', ['dashboardTenantId' => $this->otherTenant->getKey()])
        ->assertSee('tenants: ' . $this->otherTenant->getKey());
});

test('a widget follows the tenant chosen on the dashboard', function (): void {
    $all = $this->dbTenant->getKey() . ',' . $this->otherTenant->getKey();

    Livewire::test('tenant-count-widget')
        ->assertSee('tenants: ' . $all)
        ->dispatch('dashboard-tenant-updated', tenantId: $this->otherTenant->getKey())
        ->assertSee('tenants: ' . $this->otherTenant->getKey())
        ->dispatch('dashboard-tenant-updated', tenantId: null)
        ->assertSee('tenants: ' . $all);
});

test('a time frame widget follows the tenant chosen on the dashboard', function (): void {
    Livewire::test('tenant-count-time-frame-widget')
        ->dispatch('dashboard-tenant-updated', tenantId: $this->otherTenant->getKey())
        ->assertSet('seen', [$this->otherTenant->getKey()])
        ->assertSet('dashboardTenantId', $this->otherTenant->getKey());
});

test('the dashboard tells the widgets about a new tenant only', function (): void {
    Livewire::test(Dashboard::class)
        ->set('params.tenantId', $this->otherTenant->getKey())
        ->assertDispatched('dashboard-tenant-updated', tenantId: $this->otherTenant->getKey())
        ->assertNotDispatched('dashboard-params-updated');

    Livewire::test(Dashboard::class)
        ->set('params.timeFrame', TimeFrameEnum::ThisYear)
        ->assertDispatched('dashboard-params-updated')
        ->assertNotDispatched('dashboard-tenant-updated');
});

test('a tenant the user does not belong to widens nothing', function (): void {
    Livewire::test('tenant-count-widget', ['dashboardTenantId' => $this->foreignTenant->getKey()])
        ->assertSet('dashboardTenantId', null)
        ->assertSee('tenants: ' . $this->dbTenant->getKey() . ',' . $this->otherTenant->getKey());
});

test('the tenant choice ends with the widget', function (): void {
    Livewire::test('tenant-count-widget', ['dashboardTenantId' => $this->otherTenant->getKey()]);

    expect(Tenant::query()->count())->toBe(2);
});
