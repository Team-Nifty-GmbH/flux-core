<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Facades\Menu;
use FluxErp\Livewire\Navigation;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Employee;
use FluxErp\Models\Notification;
use FluxErp\Models\OrderType;
use FluxErp\Models\Permission;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Livewire\Livewire;

function createNavigationNotification(?string $route): Notification
{
    return test()->user->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'test',
        'data' => is_null($route) ? [] : ['accept' => ['route' => $route]],
    ]);
}

test('renders successfully', function (): void {
    Livewire::test(Navigation::class)
        ->assertOk();
});

test('renders for a logged in address', function (): void {
    $address = Address::factory()->create([
        'contact_id' => Contact::factory()->create()->getKey(),
        'can_login' => true,
        'is_active' => true,
    ]);

    Livewire::actingAs($address, 'web')
        ->test(Navigation::class)
        ->assertOk()
        ->assertDontSee('My Employee Profile');
});

test('shows the employee profile entry only to users with an employee', function (): void {
    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertDontSee('My Employee Profile');

    app(Employee::class)->create([
        'tenant_id' => $this->dbTenant->getKey(),
        'user_id' => $this->user->getKey(),
        'firstname' => 'Test',
        'lastname' => 'Employee',
        'is_active' => true,
    ]);

    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertSee('My Employee Profile');
});

test('passes unread notification counts per menu area to the view', function (): void {
    createNavigationNotification('tickets');

    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertViewHas('notificationCounts', fn (array $counts): bool => ($counts['tickets'] ?? 0) === 1);
});

test('passes unread notification counts per sub menu route to the view', function (): void {
    createNavigationNotification('accounting.payment-reminder-run');

    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertViewHas(
            'childNotificationCounts',
            fn (array $counts): bool => ($counts['accounting.payment-reminder-run'] ?? 0) === 1
        );
});

test('counts a sub menu detail notification on its closest sub menu route', function (): void {
    createNavigationNotification('accounting.payment-reminder-run.show');

    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertViewHas(
            'childNotificationCounts',
            fn (array $counts): bool => ($counts['accounting.payment-reminder-run'] ?? 0) === 1
        );
});

test('shows order types', function (): void {
    $orderTypes = OrderType::factory(5)
        ->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
            'is_visible_in_sidebar' => true,
        ]);

    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertSee($orderTypes->map(fn ($orderType) => Str::headline($orderType->name))->toArray());

    $orderTypes->first()->update(['is_visible_in_sidebar' => false]);
    Menu::clear();

    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertDontSee(Str::headline($orderTypes->first()->name));
});

test('navigation cache is invalidated when user permissions change', function (): void {
    Menu::clear();
    Route::middleware('auth:web')->get('navigation-cache-probe', fn () => null)
        ->name('navigation-cache-probe');
    Menu::register(route: 'navigation-cache-probe', label: 'Cache Probe Page');

    $permission = Permission::findOrCreate('navigation-cache-probe.get', 'web');

    // First render: user lacks the permission, the menu item must be filtered out
    // and the (empty) result gets cached in the session.
    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertDontSee('Cache Probe Page');

    // Permission grant happens between the two renders — exactly the situation the
    // session-side menu cache used to swallow.
    $this->user->givePermissionTo($permission);

    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertSee('Cache Probe Page');
});

test('navigation cache is invalidated when a menu condition changes', function (): void {
    Menu::clear();
    Route::middleware('auth:web')->get('condition-cache-probe', fn () => null)
        ->name('condition-cache-probe');
    $isShown = false;
    Menu::register(
        route: 'condition-cache-probe',
        label: 'Condition Probe Page',
        when: function () use (&$isShown): bool {
            return $isShown;
        }
    );

    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertDontSee('Condition Probe Page');

    $isShown = true;

    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertSee('Condition Probe Page');
});

test('renders the sub menu notification badge for dotted route names', function (): void {
    createNavigationNotification('accounting.payment-reminder-run');

    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertSeeHtml('ml-auto flex h-4 min-w-4 flex-none items-center justify-center rounded-full bg-red-500');
});

test('packages can add entries to the user menu', function (): void {
    View::composer(
        'flux::components.nav.nav',
        fn (): string => Blade::render("@push('nav-user-menu-items')<span>package-user-menu-entry</span>@endpush")
    );

    Livewire::actingAs($this->user)
        ->test(Navigation::class)
        ->assertSeeHtml('<span>package-user-menu-entry</span>');
});
