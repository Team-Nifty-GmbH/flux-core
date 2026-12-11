@php($canEditRoleDashboards = $canEdit && $this->canEditRoleDashboards)
<div class="flex items-center gap-4">
    @if (in_array(\FluxErp\Traits\Livewire\Dashboard\SupportsGrouping::class, class_uses_recursive($this)) && $canEdit)
        <template x-for="group in allGroups">
            <div class="relative">
                <x-button
                    wire:loading.attr="disabled"
                    class="dark:text-secondary-400! border-b-2 border-b-transparent text-secondary-600! focus:ring-0! focus:ring-offset-0!"
                    flat
                    x-bind:class="{'border-b-primary-600! rounded-b-none!': (group === null && $wire.group === null) || (group !== null && group === $wire.group)}"
                    x-on:click="$wire.set('group', group)"
                >
                    <x-slot:text>
                        <span x-text="group ?? '{{ __('Default') }}'"></span>
                    </x-slot>
                </x-button>
                <x-button.circle
                    x-show="editGrid && group !== null"
                    x-cloak
                    icon="x-mark"
                    wire:loading.attr="disabled"
                    wire:flux-confirm.type.error="{{ __('wire:confirm.delete', ['model' => __('Group')]) }}"
                    wire:click="deleteGroup(group)"
                    class="absolute -right-1 -top-1 h-4 w-4 cursor-pointer bg-red-500 text-white hover:bg-red-600"
                    xs
                />
            </div>
        </template>

        <x-button.circle
            x-show="editGrid"
            x-cloak
            wire:loading.attr="disabled"
            x-on:click="$tsui.open.modal('create-group-modal')"
            class="h-6 w-6 cursor-pointer bg-green-500 text-white hover:bg-green-600"
            size="sm"
        >
            <x-icon name="plus" class="h-4 w-4" />
        </x-button.circle>
    @endif
</div>
<div class="flex flex-col gap-2 md:flex-row">
    @if ($hasTimeSelector)
        <div
            x-cloak
            x-show="!editGrid"
            class="flex flex-col items-center gap-2 text-sm md:flex-row"
        >
            @if ($this->tenantOptions)
                <div class="w-full md:min-w-48">
                    <x-select.styled
                        class="p-2"
                        wire:model.live="params.tenantId"
                        :label="__('Tenant')"
                        required
                        select="label:name|value:id"
                        :options="$this->tenantOptions"
                    />
                </div>
            @endif
            <div class="w-full md:min-w-48">
                <x-select.styled
                    class="p-2"
                    wire:model.live="params.timeFrame"
                    :label="__('Time Frame')"
                    required
                    :options="resolve_static(\FluxErp\Enums\TimeFrameEnum::class, 'valuesLocalized')"
                />
            </div>
            <div
                class="w-full md:min-w-64"
                x-cloak
                x-show="$wire.params.timeFrame === 'Custom'"
            >
                <x-date range wire:model.live="params.dateRange" :label="__('Date Range')" />
            </div>
            <div class="w-full md:min-w-52">
                <x-select.styled
                    class="p-2"
                    wire:model.live="params.comparisonType"
                    :label="__('Comparison')"
                    :options="resolve_static(\FluxErp\Enums\ComparisonTypeEnum::class, 'valuesLocalized')"
                />
            </div>
            <div
                class="w-full md:min-w-64"
                x-cloak
                x-show="$wire.params.comparisonType === 'Custom'"
            >
                <x-date range wire:model.live="params.comparisonRange" :label="__('Comparison Range')" />
            </div>
        </div>
    @endif

    @if ($canEdit)
        <div class="flex flex-col items-center gap-2 md:flex-row">
            <div class="mt-4">
                <x-button
                    color="secondary"
                    loading
                    light
                    x-cloak
                    x-show="!editGrid"
                    x-on:click="editGridMode(true)"
                    icon="pencil"
                    class="shrink-0"
                />
            </div>
            @if ($canEditRoleDashboards)
                <div class="mt-4" x-cloak x-show="!editGrid">
                    <x-button
                        color="secondary"
                        light
                        x-on:click="$tsui.open.modal('save-role-dashboard-modal')"
                        :text="__('Save as role default')"
                        class="shrink-0"
                    />
                </div>
            @endif
            <div x-cloak x-show="editGrid" class="flex gap-2">
                <x-button
                    color="secondary"
                    light
                    x-on:click="$tsui.open.modal('widget-list')"
                    class="shrink-0"
                    :text="__('Add')"
                />
                @if ($this->presets)
                    <x-dropdown :text="__('Presets')" static>
                        @foreach ($this->presets as $preset)
                            <x-dropdown.items
                                :text="__($preset)"
                                wire:flux-confirm.type.warning="{{ __('wire:confirm.apply.dashboard-preset') }}"
                                wire:click="applyPreset({{ \Illuminate\Support\Js::from($preset) }})"
                            />
                        @endforeach
                    </x-dropdown>
                @endif

                <x-button
                    color="secondary"
                    light
                    loading
                    wire:flux-confirm.type.warning="{{ __('wire:confirm.reset.dashboard-group') }}"
                    wire:click="resetToRoleDashboard"
                    :text="__('Reset to default')"
                    class="shrink-0"
                />

                <x-button
                    color="indigo"
                    loading
                    x-on:click="save"
                    :text="__('Save')"
                    class="shrink-0"
                />
                <x-button
                    color="red"
                    loading
                    wire:flux-confirm.type.error="{{ __('wire:confirm.cancel.dashboard-edit') }}"
                    wire:click="resetWidgets"
                    class="shrink-0"
                    :text="__('Cancel')"
                />
            </div>
        </div>
    @endif
</div>

<x-modal
    id="create-group-modal"
    :title="__('Create New Group')"
    x-on:open="$tsui.focus('new-group-name')"
>
    <x-input
        id="new-group-name"
        x-model="newGroupName"
        :label="__('Group Name')"
    />

    <x-slot:footer>
        <x-button
            color="secondary"
            x-on:click="$tsui.close.modal('create-group-modal')"
            :text="__('Cancel')"
        />
        <x-button
            x-on:click="
                if (newGroupName.trim()) {
                    addNewGroup(newGroupName.trim());
                    $wire.set('group', newGroupName.trim());
                    newGroupName = '';
                    $tsui.close.modal('create-group-modal');
                }
            "
            :text="__('Save')"
        />
    </x-slot>
</x-modal>

@if ($canEditRoleDashboards)
    <x-modal
        id="save-role-dashboard-modal"
        :title="__('Save as role default')"
    >
        <x-select.styled
            wire:model="dashboardRoleId"
            :label="__('Role')"
            select="value:id"
            unfiltered
            :request="[
                'url' => route('search', \FluxErp\Models\Role::class),
                'method' => 'POST',
                'params' => [
                    'where' => [
                        [
                            'guard_name',
                            '=',
                            'web',
                        ],
                    ],
                ],
            ]"
        />

        <x-slot:footer>
            <x-button
                color="secondary"
                x-on:click="$tsui.close.modal('save-role-dashboard-modal')"
                :text="__('Cancel')"
            />
            <x-button
                loading
                x-bind:disabled="! $wire.dashboardRoleId"
                x-on:click="$wire.saveAsRoleDashboard($wire.dashboardRoleId).then(() => $tsui.close.modal('save-role-dashboard-modal'))"
                :text="__('Save')"
            />
        </x-slot>
    </x-modal>
@endif
