<?php

namespace FluxErp\Livewire\Order\Related;

use FluxErp\Livewire\DataTables\FixedAssetList;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;

class FixedAssets extends FixedAssetList
{
    #[Locked]
    public int $orderId;

    protected function getBuilder(Builder $builder): Builder
    {
        return $builder->where('order_id', $this->orderId);
    }
}
