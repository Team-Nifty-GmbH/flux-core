<div
    x-data="apexCharts($wire)"
    class="flex h-full max-h-full w-full flex-col gap-4 p-4 text-sm"
>
    <div class="flex w-full flex-row items-center justify-between gap-2">
        <div class="min-w-0 flex-1">
            @section('title')
            @if ($this->showTitle())
                <div class="flex w-full">
                    <h2
                        class="truncate text-lg font-semibold text-gray-700 dark:text-gray-400"
                    >
                        {{ $this->getLabel() }}
                    </h2>
                </div>
            @endif
        </div>
        @show
        <div class="flex items-center gap-2">
            @section('options')
                @if ($this instanceof \FluxErp\Contracts\HasWidgetOptions)
                    <div class="flex-none">
                        <x-dropdown
                            icon="ellipsis-vertical"
                            static
                            x-on:open="
                                $el.closest(
                                    '.grid-stack-item-content',
                                ).style.overflow = $event.detail.status
                                    ? 'visible'
                                    : 'hidden';
                                if ($event.detail.status)
                                    await loadWidgetOptions();
                            "
                        >
                            <div class="max-h-60 overflow-y-auto">
                                <template
                                    x-for="option in widgetOptions"
                                    x-bind:key="option.label"
                                >
                                    <button
                                        type="button"
                                        role="menuitem"
                                        tabindex="0"
                                        class="text-secondary-600 dark:text-dark-300 dark:hover:bg-dark-600 dark:focus:bg-dark-600 flex w-full cursor-pointer items-center px-4 py-2 text-sm whitespace-nowrap transition-colors duration-150 hover:bg-gray-100 focus:bg-gray-100 focus:outline-hidden"
                                        x-on:click="
                                            $wire.call(
                                                option.method,
                                                option.params ?? [],
                                            );
                                            $refs.dropdown.dispatchEvent(
                                                new CustomEvent('select'),
                                            );
                                        "
                                        x-text="option.label"
                                    ></button>
                                </template>
                            </div>
                        </x-dropdown>
                    </div>
                @endif

            @show
        </div>
    </div>
    <hr />
    <div
        class="group relative flex h-full min-h-0 flex-1 grow flex-col justify-between gap-4 dark:text-gray-400"
    >
        @section('chart')
            <div wire:ignore class="chart min-h-0 w-full flex-1"></div>
        @show
        <div
            x-cloak
            x-show="options.chart?.toolbar?.show !== false"
            class="absolute top-0 right-0 opacity-0 transition-opacity group-focus-within:opacity-100 group-hover:opacity-100"
        >
            <x-button.circle
                icon="arrow-down-tray"
                color="secondary"
                flat
                sm
                :title="__('Download')"
                x-on:click="download()"
            />
        </div>
    </div>
</div>
