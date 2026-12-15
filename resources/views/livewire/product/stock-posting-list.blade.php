<div
    x-data="{
        setStorageAreaSearch() {
            $tallstackuiSelect(
                'stock-posting-storage-area-id',
            ).mergeRequestParams({
                searchFields: ['code', 'name'],
                where: [
                    ['warehouse_id', '=', $wire.stockPosting.warehouse_id],
                    ['is_storage_location', '=', true],
                    ['is_active', '=', true],
                ],
            });
        },
        setTransferStorageAreaSearch() {
            $tallstackuiSelect(
                'transfer-from-storage-area-id',
            ).mergeRequestParams({
                searchFields: ['code', 'name'],
                where: [
                    ['warehouse_id', '=', $wire.stockTransfer.warehouse_id],
                    ['is_active', '=', true],
                ],
            });
            $tallstackuiSelect(
                'transfer-to-storage-area-id',
            ).mergeRequestParams({
                searchFields: ['code', 'name'],
                where: [
                    ['warehouse_id', '=', $wire.stockTransfer.to_warehouse_id],
                    ['is_active', '=', true],
                    ['is_storage_location', '=', true],
                ],
            });
        },
    }"
>
    <x-modal
        id="create-stock-posting-modal"
        :title="__('New Stock Posting')"
        x-on:open="
            $tallstackuiSelect('stock-posting-storage-area-id').clear();
            setStorageAreaSearch();
        "
    >
        <div class="flex flex-col gap-1.5">
            <x-select.styled
                wire:model="stockPosting.warehouse_id"
                :label="__('Warehouse')"
                required
                select="label:name|value:id"
                x-on:select="setStorageAreaSearch()"
                :options="$warehouses"
            />
            <div id="stock-posting-storage-area-id">
                <x-flux::warehouse.storage-area-select
                    model="stockPosting.storage_area_id"
                    :warehouse-id="$stockPosting->warehouse_id"
                    storage-location-only
                    :hint="__('Only storage areas marked as storage location can hold stock')"
                />
            </div>
            @if ($isLotTracked)
                <x-select.styled
                    wire:model="stockPosting.lot_id"
                    :label="__('Lot')"
                    select="label:lot_number|value:id"
                    unfiltered
                    :request="[
                        'url' => route('search', \FluxErp\Models\Lot::class),
                        'method' => 'POST',
                        'params' => [
                            'searchFields' => ['lot_number'],
                            'where' => [
                                ['product_id', '=', $productId],
                            ],
                            'whereNull' => ['blocked_at'],
                        ],
                    ]"
                />
            @endif
            <x-number
                wire:model="stockPosting.posting"
                :label="__('Posting')"
            />
            <x-number
                wire:model="stockPosting.purchase_price"
                :label="__('Purchase Price')"
            />
            <x-textarea
                wire:model="stockPosting.description"
                :label="__('Description')"
            />
            @if ($hasSerialNumbers)
                <hr />
                <x-select.styled
                    wire:model="stockPosting.serial_number.serial_number_range_id"
                    :label="__('Serial Number Range')"
                    select="label:type|value:id"
                    :options="$serialNumberRanges"
                />
                <x-input
                    wire:model="stockPosting.serial_number.serial_number"
                    :label="__('Serial Number')"
                />
                <x-input
                    wire:model="stockPosting.serial_number.supplier_serial_number"
                    :label="__('Supplier Serial Number')"
                />
                <x-toggle
                    wire:model="stockPosting.serial_number.use_supplier_serial_number"
                    :label="__('Use Supplier Serial Number')"
                />
            @endif
        </div>
        <x-slot:footer>
            <x-button
                color="secondary"
                light
                flat
                :text="__('Cancel')"
                x-on:click="$tsui.close.modal('create-stock-posting-modal')"
            />
            <x-button
                color="indigo"
                :text="__('Save')"
                x-on:click="
                    $wire.save().then((success) => {
                        if (success)
                            $tsui.close.modal('create-stock-posting-modal');
                    })
                "
            />
        </x-slot:footer>
    </x-modal>
    <x-modal
        id="transfer-stock-modal"
        x-on:open="
            $tallstackuiSelect('transfer-from-storage-area-id').clear();
            $tallstackuiSelect('transfer-to-storage-area-id').clear();
            setTransferStorageAreaSearch();
        "
        :title="__('Transfer Stock')"
    >
        <div class="flex flex-col gap-1.5">
            <x-select.styled
                wire:model="stockTransfer.warehouse_id"
                :label="__('Warehouse')"
                required
                select="label:name|value:id"
                x-on:select="setTransferStorageAreaSearch()"
                :options="$warehouses"
            />
            <div id="transfer-from-storage-area-id">
                <x-flux::warehouse.storage-area-select
                    model="stockTransfer.from_storage_area_id"
                    :label="__('Source Storage Area')"
                    :warehouse-id="$stockTransfer->warehouse_id"
                    required
                />
            </div>
            <x-select.styled
                wire:model="stockTransfer.to_warehouse_id"
                :label="__('Target Warehouse')"
                required
                select="label:name|value:id"
                x-on:select="
                    $tallstackuiSelect('transfer-to-storage-area-id').clear();
                    setTransferStorageAreaSearch();
                "
                :options="$warehouses"
            />
            <div id="transfer-to-storage-area-id">
                <x-flux::warehouse.storage-area-select
                    model="stockTransfer.to_storage_area_id"
                    :label="__('Target Storage Area')"
                    :warehouse-id="$stockTransfer->to_warehouse_id"
                    storage-location-only
                    required
                    :hint="__('Only storage areas marked as storage location can hold stock')"
                />
            </div>
            @if ($isLotTracked)
                <x-select.styled
                    wire:model="stockTransfer.lot_id"
                    :label="__('Lot')"
                    select="label:lot_number|value:id"
                    unfiltered
                    :request="[
                        'url' => route('search', \FluxErp\Models\Lot::class),
                        'method' => 'POST',
                        'params' => [
                            'searchFields' => ['lot_number'],
                            'where' => [
                                ['product_id', '=', $productId],
                            ],
                            'whereNull' => ['blocked_at'],
                        ],
                    ]"
                />
            @endif
            <x-number
                wire:model="stockTransfer.amount"
                :label="__('Quantity')"
            />
            <x-textarea
                wire:model="stockTransfer.description"
                :label="__('Description')"
            />
        </div>
        <x-slot:footer>
            <x-button
                color="secondary"
                light
                flat
                :text="__('Cancel')"
                x-on:click="$tsui.close.modal('transfer-stock-modal')"
            />
            <x-button
                color="indigo"
                :text="__('Save')"
                x-on:click="
                    $wire.saveTransfer().then((success) => {
                        if (success) $tsui.close.modal('transfer-stock-modal');
                    })
                "
            />
        </x-slot:footer>
    </x-modal>
</div>
