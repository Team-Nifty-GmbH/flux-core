<x-card class="w-full">
    <div class="flex flex-col gap-1.5">
        <div x-bind:class="!isEditing && 'pointer-events-none'">
            <x-select.styled
                wire:model.number="fixedAsset.order_id"
                select="label:label|value:id"
                unfiltered
                :request="[
                    'url' => route('search', \FluxErp\Models\Order::class),
                    'method' => 'POST',
                    'params' => [
                        'where' => [
                            ['tenant_id', '=', $this->fixedAsset->tenant_id],
                        ],
                        'whereRelation' => [
                            'orderType',
                            'order_type_enum',
                            '=',
                            \FluxErp\Enums\OrderTypeEnum::Purchase->value,
                        ],
                    ],
                ]"
            >
                <x-slot:label>
                    @if ($this->canOpenOrders)
                        <x-link
                            icon="link"
                            :text="__('Purchase Order')"
                            href="#"
                            wire:navigate
                            x-bind:class="
                                $wire.fixedAsset.order_id
                                    ? 'pointer-events-auto'
                                    : 'pointer-events-none'
                            "
                            x-bind:href="$wire.fixedAsset.order_id ? '{{ route('orders.id', ['id' => ':id']) }}'.replace(':id', $wire.fixedAsset.order_id) : '#'"
                        />
                    @else
                        {{ __('Purchase Order') }}
                    @endif
                </x-slot:label>
            </x-select.styled>
        </div>
        <div
            x-bind:class="
                (!isEditing || $wire.fixedAsset.disposed_at) &&
                'pointer-events-none'
            "
        >
            <x-flux::fixed-asset.fields />
        </div>
    </div>
    <x-slot:footer>
        <div class="pointer-events-none opacity-60">
            <x-number
                wire:model="fixedAsset.book_value"
                :label="__('Book Value')"
                step="0.01"
            />
        </div>
    </x-slot:footer>
</x-card>
