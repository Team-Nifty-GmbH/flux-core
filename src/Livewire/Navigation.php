<?php

namespace FluxErp\Livewire;

use FluxErp\Facades\Menu;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use Livewire\Component;

class Navigation extends Component
{
    protected const string NOTIFICATION_INDICATOR_SQL = 'IF(JSON_VALID(data), '
        . "JSON_EXTRACT(data, '$.menu_indicator'), NULL)";

    protected const string NOTIFICATION_ROUTE_SQL = 'IF(JSON_VALID(data), '
        . "JSON_EXTRACT(data, '$.accept.route'), NULL)";

    public function mount(): void
    {
        $this->markAreaRead(Route::currentRouteName());
    }

    public function render(): View|Factory|Application
    {
        $navigations = $this->getMenu();
        $routeCounts = $this->getUnreadRouteCounts();

        return view('flux::livewire.navigation', [
            'navigations' => $navigations,
            'favorites' => $this->getFavorites(),
            'notificationCounts' => $this->getNotificationCounts($routeCounts),
            'childNotificationCounts' => $this->getChildNotificationCounts($navigations, $routeCounts),
        ]);
    }

    #[On('notifications-changed')]
    public function refreshNotificationCounts(): void
    {
        // Re-render so the per-area badges pick up the latest unread counts.
    }

    public function addFavorite(string $url, ?string $name = null): void
    {
        if (! method_exists(auth()->user(), 'favorites')) {
            return;
        }

        auth()->user()
            ->favorites()
            ->create([
                'name' => $name ?: $url,
                'url' => $url,
            ]);
    }

    public function deleteFavorite(int $id): void
    {
        if (! method_exists(auth()->user(), 'favorites')) {
            return;
        }

        auth()->user()
            ->favorites()
            ->whereKey($id)
            ->delete();
    }

    protected function markAreaRead(?string $routeName): void
    {
        $user = auth()->user();

        if (! method_exists($user, 'unreadNotifications')) {
            return;
        }

        $area = Str::before($routeName ?? '', '.') ?: null;

        if (blank($area)) {
            return;
        }

        $routes = array_filter(
            array_map('strval', array_keys($this->getUnreadRouteCounts())),
            fn (string $route): bool => Str::before($route, '.') === $area
        );

        if (blank($routes)) {
            return;
        }

        $user->unreadNotifications()
            ->whereIn(DB::raw('JSON_UNQUOTE(' . static::NOTIFICATION_ROUTE_SQL . ')'), $routes)
            ->whereRaw('NOT (CAST(' . static::NOTIFICATION_INDICATOR_SQL . " AS CHAR) <=> 'false')")
            ->update(['read_at' => now()]);

        $this->dispatch('notifications-changed');
    }

    /**
     * Unread notification count per menu route, grouped in the database.
     * Mirrors Notification::menuRoute().
     */
    protected function getUnreadRouteCounts(): array
    {
        $user = auth()->user();

        if (! method_exists($user, 'unreadNotifications')) {
            return [];
        }

        $rows = $user->unreadNotifications()
            ->toBase()
            ->reorder()
            ->selectRaw(
                static::NOTIFICATION_ROUTE_SQL . ' as route, '
                . static::NOTIFICATION_INDICATOR_SQL . ' as menu_indicator, '
                . 'COUNT(*) as aggregate'
            )
            ->groupBy('route', 'menu_indicator')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $route = json_decode($row->route ?? 'null', true);

            if ($row->menu_indicator === 'false' || ! is_string($route) || ! $route) {
                continue;
            }

            $counts[$route] = ($counts[$route] ?? 0) + (int) $row->aggregate;
        }

        return $counts;
    }

    protected function getNotificationCounts(array $routeCounts): array
    {
        $counts = [];
        foreach ($routeCounts as $route => $count) {
            $area = Str::before((string) $route, '.');
            $counts[$area] = ($counts[$area] ?? 0) + $count;
        }

        return $counts;
    }

    protected function getChildNotificationCounts(Collection $navigations, array $routeCounts): array
    {
        $childRouteNames = $navigations
            ->flatMap(fn (array $navigation): array => data_get($navigation, 'children') ?? [])
            ->pluck('route_name')
            ->filter()
            ->all();

        if (blank($childRouteNames)) {
            return [];
        }

        $counts = [];

        foreach ($routeCounts as $route => $count) {
            if ($match = $this->matchClosestRoute((string) $route, $childRouteNames)) {
                $counts[$match] = ($counts[$match] ?? 0) + $count;
            }
        }

        return $counts;
    }

    protected function matchClosestRoute(string $route, array $routeNames): ?string
    {
        $match = null;

        foreach ($routeNames as $routeName) {
            if ($route !== $routeName && ! str_starts_with($route, $routeName . '.')) {
                continue;
            }

            // Among the matching ancestors the deepest one (most route segments)
            // is the most specific menu entry the notification belongs to.
            if (is_null($match) || substr_count($routeName, '.') > substr_count($match, '.')) {
                $match = $routeName;
            }
        }

        return $match;
    }

    protected function getFavorites(): ?array
    {
        if (! method_exists(auth()->user(), 'favorites')) {
            return null;
        }

        return auth()->user()
            ->favorites()
            ->get(['id', 'name', 'url'])
            ->toArray();
    }

    protected function getMenu(): Collection
    {
        $menuAll = Menu::all();
        data_forget($menuAll, 'settings.children');
        $menuHash = md5(
            serialize([$menuAll, Menu::conditionStates()])
            . '|'
            . $this->authFingerprint()
        );

        $cached = Session::get('navigations.' . $menuHash);
        if (is_array($cached)) {
            return collect($cached);
        }

        $guard = explode('_', Auth::guard()->getName());

        $navigations = Menu::forGuard($guard[1]);
        data_forget($navigations, 'settings.children');

        foreach ($navigations as $group => &$items) {
            if (data_get($items, 'children')) {
                $items['uri'] = find_common_base_uri($items);
                $items['is_virtual_uri'] = true;
            }
        }

        array_walk_recursive($navigations, function (&$item, $key): void {
            if ($key === 'label') {
                $item = __(Str::headline($item));
            }
        });

        if ($this->setting['nav']['append_links'] ?? false) {
            foreach ($this->setting['nav']['append_links'] as $index => $appendLink) {
                $appendLink['uri'] = __($appendLink['uri']);
                $navigations['append' . $index] = $appendLink;
            }
        }

        Session::put('navigations.' . $menuHash, $navigations);

        return collect($navigations);
    }

    protected function authFingerprint(): string
    {
        $user = auth()->user();

        if (! $user) {
            return 'guest';
        }

        $permissionIds = method_exists($user, 'getAllPermissions')
            ? $user->getAllPermissions()->pluck('id')->sort()->implode(',')
            : '';

        return $user->getAuthIdentifier() . ':' . $permissionIds;
    }
}
