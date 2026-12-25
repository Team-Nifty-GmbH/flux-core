<?php

namespace FluxErp\Livewire\Accounting;

use FluxErp\Actions\FixedAsset\BookFixedAssetDepreciations;
use FluxErp\Actions\FixedAsset\DeleteFixedAsset;
use FluxErp\Actions\FixedAsset\DisposeFixedAsset;
use FluxErp\Actions\FixedAsset\ReverseFixedAssetDepreciations;
use FluxErp\Actions\FixedAsset\RevertFixedAssetDisposal;
use FluxErp\Actions\FixedAsset\UpdateFixedAsset;
use FluxErp\Htmlables\TabButton;
use FluxErp\Livewire\Forms\FixedAssetForm;
use FluxErp\Models\FixedAsset as FixedAssetModel;
use FluxErp\Support\Auth\PermissionSet;
use FluxErp\Traits\Livewire\Actions;
use FluxErp\Traits\Livewire\WithTabs;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class FixedAsset extends Component
{
    use Actions, WithTabs;

    public ?int $disposalLedgerAccountId = null;

    public ?string $disposedAt = null;

    public FixedAssetForm $fixedAsset;

    #[Locked]
    public bool $hasBookedDepreciations = false;

    public array $queryString = [
        'tab' => ['except' => 'fixed-asset.general'],
    ];

    public ?string $reverseFrom = null;

    public string $tab = 'fixed-asset.general';

    public function mount(string $id): void
    {
        try {
            $this->getTabButton($this->tab);
        } catch (Throwable) {
            throw new NotFoundHttpException('Tab not found');
        }

        $fixedAsset = $this->loadFixedAsset($id);

        $this->fixedAsset->fill($fixedAsset);
        $this->hasBookedDepreciations = $fixedAsset->has_booked_depreciations;
    }

    public function render(): View|Factory|Application
    {
        return view('flux::livewire.accounting.fixed-asset');
    }

    public function getTabs(): array
    {
        return [
            TabButton::make('fixed-asset.general')
                ->text(__('General')),
            TabButton::make('fixed-asset.depreciations')
                ->text(__('Depreciation Schedule')),
            TabButton::make('fixed-asset.bookings')
                ->text(__('Bookings')),
        ];
    }

    public function book(): bool
    {
        try {
            $booked = BookFixedAssetDepreciations::make(['fixed_asset_id' => $this->fixedAsset->id])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->resetForm();
        $this->reloadTables();

        $this->toast()
            ->success(__(':count depreciations booked', ['count' => $booked]))
            ->send();

        return true;
    }

    #[Computed]
    public function canOpenOrders(): bool
    {
        return PermissionSet::make()->allows(route_to_permission('orders.id', false));
    }

    #[Renderless]
    public function delete(): void
    {
        try {
            DeleteFixedAsset::make(['id' => $this->fixedAsset->id])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->fixedAsset);

            return;
        }

        $this->redirect(route('accounting.fixed-assets'), navigate: true);
    }

    public function dispose(): bool
    {
        try {
            DisposeFixedAsset::make([
                'fixed_asset_id' => $this->fixedAsset->id,
                'disposed_at' => $this->disposedAt,
                'disposal_ledger_account_id' => $this->disposalLedgerAccountId,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->reset('disposedAt', 'disposalLedgerAccountId');
        $this->resetForm();
        $this->reloadTables();

        $this->toast()
            ->success(__(':model saved', ['model' => __('Disposal')]))
            ->send();

        return true;
    }

    public function resetForm(): void
    {
        $fixedAsset = $this->loadFixedAsset($this->fixedAsset->id);

        $this->fixedAsset->reset();
        $this->fixedAsset->fill($fixedAsset);
        $this->hasBookedDepreciations = $fixedAsset->has_booked_depreciations;
    }

    public function reverse(): bool
    {
        try {
            $reversed = ReverseFixedAssetDepreciations::make([
                'fixed_asset_id' => $this->fixedAsset->id,
                'from' => $this->reverseFrom,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->reverseFrom = null;
        $this->resetForm();
        $this->reloadTables();

        $this->toast()
            ->success(__(':count depreciations reversed', ['count' => $reversed]))
            ->send();

        return true;
    }

    public function revertDisposal(): bool
    {
        try {
            RevertFixedAssetDisposal::make(['fixed_asset_id' => $this->fixedAsset->id])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->resetForm();
        $this->reloadTables();

        $this->toast()
            ->success(__('Disposal reverted'))
            ->send();

        return true;
    }

    #[Renderless]
    public function save(): bool
    {
        try {
            if ($this->fixedAsset->disposed_at) {
                UpdateFixedAsset::make($this->fixedAsset->only(['id', 'order_id', 'order_position_id']))
                    ->checkPermission()
                    ->validate()
                    ->execute();
            } else {
                $this->fixedAsset->save();
            }
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->fixedAsset);

            return false;
        }

        $this->toast()
            ->success(__(':model saved', ['model' => __('Fixed Asset')]))
            ->send();

        return true;
    }

    public function updatedFixedAssetOrderId(): void
    {
        $this->fixedAsset->order_position_id = null;
    }

    protected function loadFixedAsset(int|string $id): FixedAssetModel
    {
        return resolve_static(FixedAssetModel::class, 'query')
            ->whereKey($id)
            ->withExists([
                'depreciations as has_booked_depreciations' => fn (Builder $query): Builder => $query
                    ->booked(),
            ])
            ->firstOrFail();
    }

    protected function reloadTables(): void
    {
        $this->dispatch('loadData')->to('data-tables.fixed-asset-depreciation-list');
        $this->dispatch('loadData')->to('accounting.fixed-asset-ledger-bookings');
    }
}
