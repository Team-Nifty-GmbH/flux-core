<?php

namespace FluxErp\Traits\Livewire\Widget;

use FluxErp\Models\Tenant;
use FluxErp\Models\User;
use FluxErp\Support\Auth\PermissionSet;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Spatie\Permission\Exceptions\UnauthorizedException;

trait Widgetable
{
    #[Locked]
    public ?string $dashboardComponent = null;

    #[Locked]
    public ?int $dashboardTenantId = null;

    protected bool $scopedToDashboardTenant = false;

    abstract public static function dashboardComponent(): array|string;

    public static function getCategory(): ?string
    {
        return null;
    }

    public static function getLabel(): string
    {
        if (app()->runningInConsole()) {
            return Str::headline(class_basename(static::class));
        }

        return __(Str::headline(class_basename(static::class)));
    }

    public function dehydrateWidgetable(): void
    {
        $this->releaseDashboardTenant();
    }

    public function hydrateWidgetable(): void
    {
        $this->ensureWidgetPermission();
        $this->scopeToDashboardTenant();
    }

    public function mountWidgetable(): void
    {
        $this->ensureWidgetPermission();
        $this->scopeToDashboardTenant();
        $this->subscribeLiveUpdates();
    }

    #[On('dashboard-tenant-updated')]
    public function onDashboardTenantUpdated(?int $tenantId = null): void
    {
        $this->dashboardTenantId = $tenantId ?: null;
        $this->scopeToDashboardTenant();

        if (($method = $this->liveUpdateMethod()) !== '$refresh') {
            $this->{$method}();
        }
    }

    public function placeholder(): View
    {
        if (method_exists(parent::class, 'placeholder')) {
            return parent::placeholder();
        }

        return view('flux::livewire.placeholders.box');
    }

    public function showTitle(): bool
    {
        return true;
    }

    protected function ensureWidgetPermission(): void
    {
        if (is_null($this->dashboardComponent)) {
            return;
        }

        $permission = 'widget.' . $this->getName();

        if (! PermissionSet::make()->allows($permission)) {
            throw UnauthorizedException::forPermissions([$permission]);
        }
    }

    protected function isDateDependent(): bool
    {
        return in_array(IsTimeFrameAwareWidget::class, class_uses_recursive($this));
    }

    protected function liveUpdateMethod(): string
    {
        return match (true) {
            method_exists($this, 'calculateByTimeFrame') => 'calculateByTimeFrame',
            method_exists($this, 'loadData') => 'loadData',
            default => '$refresh',
        };
    }

    protected function liveUpdates(): array
    {
        return [];
    }

    protected function liveUpdateListeners(): array
    {
        $listeners = [];

        foreach ($this->liveUpdates() as $channel => $models) {
            if (blank($channel)) {
                continue;
            }

            foreach ($models as $model => $events) {
                $eventPrefix = class_basename(resolve_static($model, 'class'));

                if (in_array('deleted', $events)) {
                    $events[] = 'restored';
                }

                foreach (array_unique($events) as $event) {
                    $listeners[] = [$channel, '.' . $eventPrefix . ucfirst($event)];
                }
            }
        }

        return $listeners;
    }

    protected function modelChannel(string $model, int|string|null $key = null): string
    {
        return is_null($key)
            ? resolve_static($model, 'getBroadcastChannel')
            : resolve_static($model, 'recordBroadcastChannel', ['key' => $key]);
    }

    protected function releaseDashboardTenant(): void
    {
        if ($this->scopedToDashboardTenant) {
            Context::forget('user_tenant_ids');
            $this->scopedToDashboardTenant = false;
        }
    }

    /**
     * Narrows the tenants UserTenantScope allows to the one chosen on the dashboard, for the rest of this component's
     * request; dehydrate lifts it again. A tenant outside the user's tenants is dropped, it never widens anything.
     */
    protected function scopeToDashboardTenant(): void
    {
        $this->releaseDashboardTenant();

        $user = auth()->user();

        if (! $this->dashboardTenantId || ! $user instanceof User) {
            return;
        }

        if (
            ! resolve_static(Tenant::class, 'query')
                ->whereKey($this->dashboardTenantId)
                ->exists()
        ) {
            $this->dashboardTenantId = null;

            return;
        }

        // The cache UserTenantScope reads, so every tenant scoped query of the widget follows without knowing.
        Context::add('user_tenant_ids', [$user->getKey() => [$this->dashboardTenantId]]);
        $this->scopedToDashboardTenant = true;
    }

    protected function subscribeLiveUpdates(): void
    {
        $listeners = $this->liveUpdateListeners();
        $midnightIn = $this->isDateDependent()
            ? now()->addDay()->startOfDay()->getTimestampMs() - now()->getTimestampMs() + random_int(5000, 30000)
            : null;

        if (! $listeners && is_null($midnightIn)) {
            return;
        }

        $this->js(
            'window.fluxWidgetLiveUpdates($wire, ' . json_encode([
                'method' => $this->liveUpdateMethod(),
                'listeners' => $listeners,
                'midnightIn' => $midnightIn,
            ]) . ')'
        );
    }
}
