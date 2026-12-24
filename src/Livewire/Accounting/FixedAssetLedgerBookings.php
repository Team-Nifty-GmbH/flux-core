<?php

namespace FluxErp\Livewire\Accounting;

use FluxErp\Livewire\DataTables\LedgerBookingList;
use FluxErp\Models\FixedAsset;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Modelable;

class FixedAssetLedgerBookings extends LedgerBookingList
{
    #[Modelable]
    public ?int $fixedAssetId = null;

    public function getBuilder(Builder $builder): Builder
    {
        return parent::getBuilder($builder)
            ->where('source_type', morph_alias(FixedAsset::class))
            ->where('source_id', $this->fixedAssetId);
    }
}
