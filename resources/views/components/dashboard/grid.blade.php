@if ($this->sync)
    <div
        x-init="reInitPlaceholder"
        class="grid-stack"
        id="stack-1"
        wire:ignore.self
    >
        @foreach ($this->widgets as $widget)
            <div
                class="grid-stack-item z-0 rounded-lg"
                gs-id="{{ $widget['id'] }}"
                gs-w="{{ $widget['width'] }}"
                gs-h="{{ $widget['height'] }}"
                gs-x="{{ $widget['order_column'] }}"
                gs-y="{{ $widget['order_row'] }}"
            >
                <div
                    class="grid-stack-item-content dark:bg-secondary-600 h-full w-full animate-pulse bg-gray-100"
                ></div>
            </div>
        @endforeach
    </div>
@else
    <div
        class="grid-stack"
        id="stack-2"
        wire:key="grid-{{ $this->group ?? 'default' }}"
    >
        @forelse (collect($this->widgets)->filter(fn (array $widget) => data_get($widget, 'group') === $this->group) as $widget)
            <div
                class="grid-stack-item z-0 rounded-lg"
                gs-id="{{ $widget['id'] }}"
                gs-w="{{ $widget['width'] }}"
                gs-h="{{ $widget['height'] }}"
                gs-x="{{ $widget['order_column'] }}"
                gs-y="{{ $widget['order_row'] }}"
            >
                <div
                    class="grid-stack-item-content"
                    x-bind:class="{ 'border-4 border-primary-500': editGrid }"
                >
                    <div class="absolute top-2 right-2 z-10">
                        <x-button.circle
                            x-cloak
                            x-show="editGrid"
                            wire:loading.attr="disabled"
                            x-on:click="removeWidget({{ \Illuminate\Support\Js::from($widget['id']) }})"
                            class="h-4 w-4 cursor-pointer text-gray-400 shadow-md"
                            icon="trash"
                            color="red"
                        />
                    </div>
                    <div
                        class="w-full"
                        x-bind:class="{ 'pointer-events-none': editGrid }"
                    >
                        @livewire(
                            $widget['component_name'],
                            array_merge($this->getWidgetAttributes(), [
                                'config' => data_get($widget, 'config'),
                                'dashboardComponent' => $this->getName(),
                                'dashboardTenantId' => data_get($this->params, 'tenantId'),
                                'widgetId' => $widget['id'],
                                'wire:model' => $this->wireModel(),
                                'lazy' => true,
                            ]),
                            key(uniqid())
                        )
                    </div>
                </div>
            </div>
        @empty
            <div class="col-span-12 h-96"></div>
        @endforelse
    </div>
@endif
