<div>
    <div class="gap-6 lg:flex">
        <div
            class="min-w-0 flex-1"
            x-on:data-table-row-clicked="
                $wire.warehouseId = $event.detail.record.id
            "
        >
            @include('tall-datatables::livewire.data-table')
        </div>
        <div class="min-w-0 grow">
            <livewire:product.stock-posting-list
                :product-id="$product->id"
                wire:model="warehouseId"
            />
        </div>
    </div>
</div>
