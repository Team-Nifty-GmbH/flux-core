<div
    class="flex h-full flex-col gap-4 p-4"
    x-data="{
        format(value) {
            return value === undefined || value === null
                ? ''
                : Number(value).toLocaleString(document.documentElement.lang, {
                      minimumFractionDigits: 2,
                      maximumFractionDigits: 2,
                  });
        },
        monthLabel(month) {
            return new Date(month + '-01T00:00:00').toLocaleDateString(
                document.documentElement.lang,
                { month: 'short', year: 'numeric' },
            );
        },
    }"
>
    <div>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2
                class="truncate text-lg font-semibold text-gray-700 dark:text-gray-400"
            >
                {{ $this->getLabel() }}
            </h2>
            <div class="flex items-center gap-2">
                <x-select.native
                    wire:model.live="direction"
                    :options="[
                        ['value' => 'sales', 'label' => __('Sales')],
                        ['value' => 'purchase', 'label' => __('Purchase')],
                    ]"
                />
                <x-button
                    :text="__('Export')"
                    icon="arrow-down-tray"
                    color="secondary"
                    flat
                    wire:click="export()"
                />
            </div>
        </div>
        <hr class="mt-2" />
    </div>
    <div class="overflow-auto">
        <table class="w-full text-sm tabular-nums">
            <thead>
                <tr
                    class="text-left text-xs font-medium tracking-wider text-gray-500 uppercase dark:text-gray-400"
                >
                    <th class="pb-2">{{ __('Ledger Account') }}</th>
                    <template x-for="month in $wire.months" x-bind:key="month">
                        <th
                            class="pb-2 pl-4 text-right whitespace-nowrap"
                            x-text="monthLabel(month)"
                        ></th>
                    </template>
                    <th class="pb-2 pl-4 text-right">{{ __('Total') }}</th>
                </tr>
            </thead>
            <tbody>
                <template
                    x-for="row in $wire.rows"
                    x-bind:key="row.id ?? 'none'"
                >
                    <tr class="border-t border-gray-100 dark:border-gray-700">
                        <td
                            class="py-1.5 whitespace-nowrap text-gray-700 dark:text-gray-300"
                            x-text="row.label"
                        ></td>
                        <template
                            x-for="month in $wire.months"
                            x-bind:key="month"
                        >
                            <td
                                class="py-1.5 pl-4 text-right whitespace-nowrap"
                            >
                                <template
                                    x-if="row.months[month] !== undefined"
                                >
                                    <button
                                        type="button"
                                        class="hover:text-primary-600 dark:hover:text-primary-400 rounded hover:underline focus-visible:outline-2"
                                        x-text="format(row.months[month])"
                                        x-on:click="$wire.show(row.id, month)"
                                    ></button>
                                </template>
                            </td>
                        </template>
                        <td
                            class="py-1.5 pl-4 text-right font-medium whitespace-nowrap"
                            x-text="format(row.total)"
                        ></td>
                    </tr>
                </template>
                <tr x-cloak x-show="$wire.rows.length === 0">
                    <td
                        colspan="99"
                        class="py-4 text-center text-gray-400 dark:text-gray-500"
                    >
                        {{ __('No invoices in this period') }}
                    </td>
                </tr>
            </tbody>
            <tfoot x-cloak x-show="$wire.rows.length > 0">
                <tr
                    class="border-t-2 border-gray-200 font-medium dark:border-gray-600"
                >
                    <td class="py-1.5">{{ __('Total') }}</td>
                    <template x-for="month in $wire.months" x-bind:key="month">
                        <td
                            class="py-1.5 pl-4 text-right whitespace-nowrap"
                            x-text="format($wire.totals[month])"
                        ></td>
                    </template>
                    <td
                        class="py-1.5 pl-4 text-right whitespace-nowrap"
                        x-text="format($wire.total)"
                    ></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>
