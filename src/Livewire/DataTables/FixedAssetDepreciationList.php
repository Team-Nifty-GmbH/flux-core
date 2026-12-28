<?php

namespace FluxErp\Livewire\DataTables;

use FluxErp\Enums\FixedAssetDepreciationStatusEnum;
use FluxErp\Models\FixedAssetDepreciation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Modelable;

class FixedAssetDepreciationList extends BaseDataTable
{
    #[Modelable]
    public ?int $fixedAssetId = null;

    public array $columnLabels = [
        'sequence' => 'Sequence',
        'book_value_after' => 'Book Value',
        'status' => 'Status',
    ];

    public array $enabledCols = [
        'sequence',
        'booking_date',
        'amount',
        'book_value_after',
        'status',
    ];

    public bool $orderAsc = true;

    public string $orderBy = 'sequence';

    public array $formatters = [
        'booking_date' => 'date',
        'amount' => 'money',
        'book_value_after' => 'money',
        'status' => ['badge', [
            FixedAssetDepreciationStatusEnum::Booked->value => 'green',
            FixedAssetDepreciationStatusEnum::DepreciatedElsewhere->value => 'emerald',
            FixedAssetDepreciationStatusEnum::Disposed->value => 'slate',
            FixedAssetDepreciationStatusEnum::Due->value => 'amber',
            FixedAssetDepreciationStatusEnum::Open->value => 'gray',
        ]],
    ];

    public array $sortable = [
        'sequence',
        'booking_date',
    ];

    protected string $model = FixedAssetDepreciation::class;

    protected function getBuilder(Builder $builder): Builder
    {
        return $builder
            ->withExists([
                'fixedAsset as is_externally_depreciated' => fn (Builder $query): Builder => $query
                    ->externallyDepreciatedAt('fixed_asset_depreciations.booking_date'),
                'fixedAsset as is_after_disposal' => fn (Builder $query): Builder => $query
                    ->disposedBefore('fixed_asset_depreciations.booking_date'),
            ])
            ->where('fixed_asset_depreciations.fixed_asset_id', $this->fixedAssetId);
    }

    protected function augmentItemArray(array &$itemArray, Model $item): void
    {
        $status = match (true) {
            ! is_null($item->ledger_booking_id) => FixedAssetDepreciationStatusEnum::Booked,
            $item->is_externally_depreciated => FixedAssetDepreciationStatusEnum::DepreciatedElsewhere,
            $item->is_after_disposal => FixedAssetDepreciationStatusEnum::Disposed,
            $item->booking_date->lte(today()) => FixedAssetDepreciationStatusEnum::Due,
            default => FixedAssetDepreciationStatusEnum::Open,
        };

        $itemArray['status'] = $status->value;
    }
}
