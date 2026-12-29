<?php

use FluxErp\Enums\ComparisonTypeEnum;
use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Livewire\Project\Dashboard as ProjectDashboard;
use FluxErp\Models\Language;
use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use FluxErp\Settings\CoreSettings;
use Illuminate\Support\Facades\Context;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->otherTenant = Tenant::factory()->create(['is_active' => true]);
    $this->thirdTenant = Tenant::factory()->create(['is_active' => true]);
    $this->user->tenants()->sync([
        $this->dbTenant->getKey(),
        $this->otherTenant->getKey(),
        $this->thirdTenant->getKey(),
    ]);
    Context::flush();
});

test('the dashboard opens with the time frame the user chose last', function (): void {
    Livewire::test(Dashboard::class)
        ->set('params.timeFrame', TimeFrameEnum::ThisYear);

    Livewire::test(Dashboard::class)
        ->assertSet('params.timeFrame', TimeFrameEnum::ThisYear);
});

test('the dashboard opens with the custom ranges the user chose last', function (): void {
    Livewire::test(Dashboard::class)
        ->set('params.timeFrame', TimeFrameEnum::Custom)
        ->set('params.dateRange', ['2026-03-01', '2026-03-31'])
        ->set('params.comparisonType', ComparisonTypeEnum::Custom)
        ->set('params.comparisonRange', ['2025-03-01', '2025-03-31']);

    Livewire::test(Dashboard::class)
        ->assertSet('params.timeFrame', TimeFrameEnum::Custom)
        ->assertSet('params.dateRange', ['2026-03-01', '2026-03-31'])
        ->assertSet('params.comparisonType', ComparisonTypeEnum::Custom)
        ->assertSet('params.comparisonRange', ['2025-03-01', '2025-03-31']);
});

test('the dashboard opens with the tenant the user chose last', function (): void {
    Livewire::test(Dashboard::class)
        ->set('params.tenantId', $this->otherTenant->getKey());

    Livewire::test(Dashboard::class)
        ->assertSet('params.tenantId', $this->otherTenant->getKey());
});

test('a remembered tenant the user lost falls back to all', function (): void {
    Livewire::test(Dashboard::class)
        ->set('params.tenantId', $this->otherTenant->getKey());

    $this->user->tenants()->sync([$this->dbTenant->getKey(), $this->thirdTenant->getKey()]);
    Context::flush();

    Livewire::test(Dashboard::class)
        ->assertSet('params.tenantId', null);
});

test('a remembered time frame that no longer exists falls back to the core settings', function (): void {
    $settings = app(CoreSettings::class);
    $settings->dashboard_time_frame = TimeFrameEnum::Last90Days;
    $settings->save();

    $this->user->calendarUserSettings()->create([
        'cache_key' => Dashboard::class,
        'component' => Dashboard::class,
        'settings' => ['timeFrame' => 'Next Decade', 'comparisonType' => 'Whatever'],
    ]);

    Livewire::test(Dashboard::class)
        ->assertSet('params.timeFrame', TimeFrameEnum::Last90Days)
        ->assertSet('params.comparisonType', ComparisonTypeEnum::Auto);
});

test('remembered values of the wrong shape are dropped', function (): void {
    $this->user->calendarUserSettings()->create([
        'cache_key' => Dashboard::class,
        'component' => Dashboard::class,
        'settings' => [
            'timeFrame' => TimeFrameEnum::Custom,
            'dateRange' => 'not a range',
            'tenantId' => true,
        ],
    ]);

    Livewire::test(Dashboard::class)
        ->assertSet('params.timeFrame', TimeFrameEnum::Custom)
        ->assertSet('params.dateRange', null)
        ->assertSet('params.tenantId', null);
});

test('only the selection is stored', function (): void {
    Livewire::test(Dashboard::class)
        ->set('params.foreign', 'value')
        ->set('params.timeFrame', TimeFrameEnum::ThisYear);

    expect($this->user->getCalendarSettings(Dashboard::class)->value('settings'))
        ->toHaveKey('timeFrame', TimeFrameEnum::ThisYear)
        ->not->toHaveKey('foreign');
});

test('the choice of one user leaves other users and other dashboards alone', function (): void {
    Livewire::test(Dashboard::class)
        ->set('params.timeFrame', TimeFrameEnum::ThisYear);

    Livewire::test(ProjectDashboard::class)
        ->assertSet('params.timeFrame', TimeFrameEnum::ThisMonth);

    $this->actingAs(User::factory()->create(['language_id' => Language::factory()->create()->getKey()]));

    Livewire::test(Dashboard::class)
        ->assertSet('params.timeFrame', TimeFrameEnum::ThisMonth);
});
