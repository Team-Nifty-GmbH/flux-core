<div
    x-data="{
        calculatePositionTotal(position) {
            if (!position || typeof position.is_net === 'undefined') {
                return 0;
            }

            if (position.is_alternative) {
                return 0;
            }

            const unitPrice = position.is_net
                ? position.unit_net_price
                : position.unit_gross_price;
            const subtotal =
                parseFloat(position.amount || 0) * parseFloat(unitPrice || 0);
            const discount = parseFloat(position.discount_percentage || 0);

            return subtotal * (1 - discount);
        },
        getSubtotal() {
            if (!$wire.replicateOrder?.order_positions) {
                return 0;
            }

            return $wire.replicateOrder.order_positions.reduce(
                (total, position) => {
                    return total + this.calculatePositionTotal(position);
                },
                0,
            );
        },
        getTotalAmount() {
            let total = this.getSubtotal();

            for (const discount of $wire.parentOrder?.discounts || []) {
                if (discount.is_percentage) {
                    total = total * (1 - parseFloat(discount.discount));
                } else {
                    total = total - parseFloat(discount.discount);
                }
            }

            return total;
        },
    }"
>
    <div class="mx-auto max-w-(--breakpoint-2xl) px-4 pb-6 sm:px-6 lg:px-8">
        <div
            class="mx-auto pb-6 md:flex md:items-center md:justify-between md:space-x-5"
        >
            <div class="flex items-center gap-5">
                <x-avatar :image="data_get($parentOrder, 'avatarUrl', '')" />
                <div>
                    <h1
                        class="text-2xl font-bold text-gray-900 dark:text-gray-50"
                    >
                        {{ $this->getTitle() }}
                    </h1>
                    <p
                        class="text-sm font-medium text-gray-500 dark:text-gray-400"
                    >
                        {{ __("Parent Order") }}: {{ data_get($parentOrder, "order_number") }} • {{ data_get($parentOrder, "address_invoice.name") }}
                    </p>
                </div>
            </div>
        </div>

        <x-card>
            <div class="mb-6">
                <x-select.styled
                    wire:model="replicateOrder.order_type_id"
                    required
                    :label="__('Select Order Type')"
                    select="label:name|value:id"
                    :options="$availableOrderTypes"
                />
            </div>

            <div class="mb-4 flex items-end gap-3">
                <div class="flex-1">
                    <x-number
                        wire:model="percentage"
                        :label="__('Take all with percentage')"
                        min="0"
                        max="100"
                        step="0.01"
                        :placeholder="__('Enter percentage (e.g. 50 for 50%)')"
                    />
                </div>
                <x-button
                    color="indigo"
                    :text="__('Take All')"
                    loading="takeOrderPositions"
                    wire:click="takeOrderPositions()"
                    x-bind:disabled="!$wire.percentage || $wire.percentage <= 0"
                />
            </div>

            <hr class="mb-6" />

            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <div>
                    <h3 class="text-md mb-4 font-semibold">
                        {{ __("Available Positions") }}
                    </h3>
                    <div class="overflow-hidden rounded-lg border">
                        <livewire:order.replicate-order-position-list
                            :order-id="$orderId"
                            :already-taken-positions="array_column($replicateOrder->order_positions, 'id')"
                            :type="$type"
                            wire:model="selectedPositions"
                            lazy
                        />
                    </div>
                    <div class="mt-4 flex justify-end">
                        <x-button
                            color="indigo"
                            :text="__('Take')"
                            x-show="$wire.selectedPositions.length > 0"
                            x-cloak
                            loading="takeOrderPositions"
                            wire:click="takeOrderPositions()"
                        />
                    </div>
                </div>

                <div>
                    <h3 class="text-md mb-4 font-semibold">
                        {{ __("Selected Positions") }}
                    </h3>
                    <div class="space-y-2">
                        @forelse ($replicateOrder->order_positions as $index => $position)
                            @if (data_get($position, "is_free_text"))
                                <div
                                    class="dark:bg-secondary-700 flex items-center justify-between rounded bg-gray-100 px-3 py-2 font-semibold"
                                >
                                    <span
                                        >{{ data_get($position, "name") }}</span
                                    >
                                    <x-button
                                        color="red"
                                        icon="trash"
                                        sm
                                        wire:click="removePosition({{ $index }})"
                                        loading="removePosition({{ $index }})"
                                    />
                                </div>
                            @else
                                <x-flux::list-item :item="[]">
                                    <x-slot:value>
                                        <div
                                            class="flex w-full items-start justify-between"
                                        >
                                            <div class="flex-1">
                                                <span>
                                                    {{ data_get($position, "name") }}
                                                </span>
                                                @if (data_get($position, "is_alternative"))
                                                    <x-badge
                                                        :text="__('Alternative')"
                                                        color="red"
                                                    />
                                                @endif
                                                <div
                                                    class="text-sm text-gray-600 dark:text-gray-400"
                                                >
                                                    {!! resolve_static(\FluxErp\Support\Html\RichTextSanitizer::class, "sanitize", ["html" => data_get($position, "description")]) !!}
                                                </div>
                                            </div>
                                            <div class="ml-4 text-right">
                                                <div class="font-semibold">
                                                    <span
                                                        x-text="calculatePositionTotal($wire.replicateOrder.order_positions?.[{{ $index }}] || {}).toLocaleString(document.documentElement.lang, {minimumFractionDigits: 2, maximumFractionDigits: 2})"
                                                    ></span>
                                                    {{ data_get($parentOrder, "currency.symbol") }}
                                                </div>
                                                <div
                                                    class="text-sm text-gray-600 dark:text-gray-400"
                                                >
                                                    {{ Number::currency((data_get($position, "is_net") ? data_get($position, "unit_net_price") : data_get($position, "unit_gross_price")) ?? 0, data_get($parentOrder, "currency.iso")) }}
                                                    @if (data_get($position, "unit_abbreviation"))
                                                        / {{ data_get($position, "unit_abbreviation") }}
                                                    @endif
                                                </div>
                                                @if (data_get($position, "discount_percentage") && bccomp(data_get($position, "discount_percentage"), 0) === 1)
                                                    <div
                                                        class="text-sm text-red-500"
                                                    >
                                                        -{{ Number::percentage(bcmul(data_get($position, "discount_percentage") ?? 0, 100), 2) }} {{ __("Discount") }}
                                                    </div>
                                                @endif
                                            </div>
                                        </div>
                                    </x-slot:value>
                                    <x-slot:actions>
                                        <x-number
                                            wire:model.number="replicateOrder.order_positions.{{ $index }}.amount"
                                            min="0"
                                            :max="data_get($position, 'amount', 0)"
                                        />
                                        <x-button
                                            color="red"
                                            icon="trash"
                                            wire:click="removePosition({{ $index }})"
                                            loading="removePosition({{ $index }})"
                                        />
                                    </x-slot:actions>
                                </x-flux::list-item>
                            @endif
                        @empty
                            <div class="py-8 text-center text-gray-500">
                                {{ __("No positions selected") }}
                            </div>
                        @endforelse
                    </div>

                    <div
                        class="mt-4 rounded-lg bg-gray-50 p-4 dark:bg-gray-800"
                        x-show="$wire.replicateOrder.order_positions.length > 0"
                        x-cloak
                    >
                        @if (count(data_get($parentOrder, "discounts") ?? []) > 0)
                            <div
                                class="flex items-center justify-between text-gray-600 dark:text-gray-400"
                            >
                                <span>{{ __("Subtotal net") }}:</span>
                                <span
                                    x-html="$nuxbe.format.money(getSubtotal(), {colored: true, currency: '{{ data_get($parentOrder, 'currency.iso') }}'})"
                                ></span>
                            </div>
                            @foreach (data_get($parentOrder, "discounts") ?? [] as $discount)
                                <div
                                    class="flex items-center justify-between text-sm text-gray-600 dark:text-gray-400"
                                >
                                    <span>
                                        {{ data_get($discount, "name") ?? __("Discount") }}
                                    </span>
                                    <span class="text-red-500">
                                        @if (data_get($discount, "is_percentage"))
                                            -{{ Number::percentage(bcmul(data_get($discount, "discount") ?? 0, 100), 2) }}
                                        @else
                                            -{{ Number::currency(data_get($discount, "discount"), data_get($parentOrder, "currency.iso")) }}
                                        @endif
                                    </span>
                                </div>
                            @endforeach
                            <hr class="my-2" />
                        @endif

                        <div class="flex items-center justify-between">
                            <span class="font-semibold">
                                {{ __("Total") }}:
                            </span>
                            <span class="text-lg font-bold">
                                <span
                                    x-html="$nuxbe.format.money(getTotalAmount(), {colored: true, currency: '{{ data_get($parentOrder, 'currency.iso') }}'})"
                                ></span>
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="mt-6 flex justify-end gap-2">
                <x-button
                    color="secondary"
                    light
                    :text="__('Cancel')"
                    :href="route('orders.id', ['id' => $orderId])"
                    wire:navigate
                />
                <x-button
                    color="indigo"
                    :text="$this->getTitle()"
                    wire:click="save()"
                    loading="save()"
                    x-bind:disabled="
                        !$wire.replicateOrder.order_type_id ||
                        !$wire.replicateOrder.order_positions.length
                    "
                />
            </div>
        </x-card>
    </div>
</div>
