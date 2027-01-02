<div class="dark:divide-dark-600 flex flex-col gap-4 divide-y divide-gray-200">
    <div
        class="flex flex-col gap-2"
        x-data="{
            formatter: @js(resolve_static(\FluxErp\Models\Task::class, 'typeScriptAttributes')),
        }"
    >
        @section('task-content')
            <x-input
                x-bind:readonly="!isEditing"
                wire:model="task.name"
                :label="__('Name')"
            />
            @section('task.model')
                <x-link
                    sm
                    href="#"
                    icon="link"
                    x-cloak
                    x-show="$wire.task.modelUrl"
                    x-bind:href="$wire.task.modelUrl"
                    wire:navigate
                >
                    <x-slot:text>
                        <span x-text="$wire.task.modelLabel"></span>
                    </x-slot:text>
                </x-link>
            @show
            @section('task-content.selects')
                @section('task-content.selects.project')
                    <div
                        x-show="$wire.task.id"
                        x-bind:class="{ 'pointer-events-none': !isEditing }"
                    >
                        <x-select.styled
                            wire:model="task.project_id"
                            x-bind:readonly="!isEditing"
                            select="label:label|value:id"
                            unfiltered
                            :request="[
                                'url' => route('search', \FluxErp\Models\Project::class),
                                'method' => 'POST',
                            ]"
                        >
                            <x-slot:label>
                                <x-link
                                    icon="link"
                                    :text="__('Project')"
                                    href="#"
                                    class="pointer-events-auto"
                                    wire:navigate
                                    x-bind:href="$wire.task.project_id ? '{{ route('projects.id', ':id') }}'.replace(':id', $wire.task.project_id) : '#'"
                                />
                            </x-slot:label>
                        </x-select.styled>
                    </div>
                @show
                @section('task-content.selects.responsible-users')
                    <div x-bind:class="{ 'pointer-events-none': !isEditing }">
                        <x-select.styled
                            :label="__('Responsible User')"
                            autocomplete="off"
                            wire:model="task.responsible_user_id"
                            x-bind:readonly="!isEditing"
                            select="label:label|value:id"
                            unfiltered
                            :request="[
                                'url' => route('search', \FluxErp\Models\User::class),
                                'method' => 'POST',
                                'params' => [
                                    'with' => 'media',
                                ],
                            ]"
                        />
                    </div>
                @show
            @show
            <div
                class="flex justify-between gap-x-4"
                x-bind:class="{ 'pointer-events-none': !isEditing }"
            >
                @section('task-content.dates')
                    @section('task-content.start')
                        <div class="flex flex-col gap-2">
                            <div class="flex flex-row gap-x-4">
                                <x-date
                                    :label="__('Start Date')"
                                    wire:model="task.start_date"
                                    x-bind:readonly="!isEditing"
                                />
                                <x-input
                                    type="time"
                                    :label="__('Start Time')"
                                    wire:model="task.start_time"
                                    x-bind:readonly="!isEditing"
                                />
                            </div>
                            <div
                                class="flex flex-col gap-2"
                                x-cloak
                                x-show="$wire.task.start_date"
                                x-bind:class="{
                                    'pointer-events-none': !isEditing,
                                }"
                            >
                                <x-toggle
                                    :label="__('Start Reminder')"
                                    wire:model="task.has_start_reminder"
                                    x-bind:disabled="!isEditing"
                                />
                                <div
                                    x-cloak
                                    x-show="$wire.task.has_start_reminder"
                                >
                                    <x-number
                                        :label="__('Remind Minutes Before')"
                                        wire:model="task.start_reminder_minutes_before"
                                        x-bind:readonly="!isEditing"
                                        min="0"
                                        :hint="__('Leave empty for reminder at start time')"
                                    />
                                </div>
                            </div>
                        </div>
                    @show
                    @section('task-content.due')
                        <div class="flex flex-col gap-2">
                            <div class="flex flex-row gap-x-4">
                                <x-date
                                    :label="__('Due Date')"
                                    wire:model="task.due_date"
                                    x-bind:readonly="!isEditing"
                                />
                                <x-input
                                    type="time"
                                    :label="__('Due Time')"
                                    wire:model="task.due_time"
                                    x-bind:readonly="!isEditing"
                                />
                            </div>
                            <div
                                class="flex flex-col gap-2"
                                x-cloak
                                x-show="$wire.task.due_date"
                                x-bind:class="{
                                    'pointer-events-none': !isEditing,
                                }"
                            >
                                <x-toggle
                                    :label="__('Due Reminder')"
                                    wire:model="task.has_due_reminder"
                                    x-bind:disabled="!isEditing"
                                />
                                <div
                                    x-cloak
                                    x-show="$wire.task.has_due_reminder"
                                >
                                    <x-number
                                        :label="__('Remind Minutes Before')"
                                        wire:model="task.due_reminder_minutes_before"
                                        x-bind:readonly="!isEditing"
                                        min="0"
                                        :hint="__('Leave empty for reminder at due time')"
                                    />
                                </div>
                            </div>
                        </div>
                    @show
                @show
            </div>
            @section('task-content.multi-selects')
                <x-flux::state
                    x-bind:class="{ 'pointer-events-none': !isEditing }"
                    class="w-full"
                    align="bottom-start"
                    :label="__('Task state')"
                    wire:model="task.state"
                    formatters="formatter.state"
                    available="availableStates"
                />
            @show
            <x-number
                x-bind:readonly="!isEditing"
                :label="__('Priority')"
                wire:model="task.priority"
                min="0"
            />
            <x-flux::editor
                x-model="isEditing"
                wire:model="task.description"
                scope="task"
                :label="__('Description')"
            />
            <div x-bind:class="{ 'pointer-events-none': !isEditing }">
                <x-select.styled
                    :label="__('Categories')"
                    wire:model="task.categories"
                    x-bind:readonly="!isEditing"
                    multiple
                    select="label:label|value:id"
                    unfiltered
                    :request="[
                        'url' => route('search', \FluxErp\Models\Category::class),
                        'method' => 'POST',
                        'params' => [
                            'where' => [
                                [
                                    'model_type',
                                    '=',
                                    morph_alias(\FluxErp\Models\Task::class),
                                ],
                            ],
                        ],
                    ]"
                />
            </div>
            <div x-bind:class="{ 'pointer-events-none': !isEditing }">
                <x-select.styled
                    :label="__('Assigned')"
                    autocomplete="off"
                    multiple
                    wire:model="task.users"
                    x-bind:readonly="!isEditing"
                    select="label:label|value:id"
                    unfiltered
                    :request="[
                        'url' => route('search', \FluxErp\Models\User::class),
                        'method' => 'POST',
                        'params' => [
                            'with' => 'media',
                        ],
                    ]"
                />
            </div>
            <div
                class="col-span-2"
                x-bind:class="{ 'pointer-events-none': !isEditing }"
            >
                <x-select.styled
                    multiple
                    x-bind:disabled="!isEditing"
                    wire:model.number="task.tags"
                    select="label:label|value:id"
                    unfiltered
                    :request="[
                        'url' => route('search', \FluxErp\Models\Tag::class),
                        'method' => 'POST',
                        'params' => [
                            'option-value' => 'id',
                            'where' => [
                                [
                                    'type',
                                    '=',
                                    morph_alias(\FluxErp\Models\Task::class),
                                ],
                            ],
                        ],
                    ]"
                >
                    <x-slot:label>
                        <div class="flex items-center gap-2">
                            <x-label :label="__('Tags')" />
                            @canAction(\FluxErp\Actions\Tag\CreateTag::class)
                                <x-button.circle
                                    sm
                                    icon="plus"
                                    color="emerald"
                                    wire:click="addTag($nuxbe.promptValue())"
                                    wire:flux-confirm.prompt="{{ __('New Tag') }}||{{ __('Cancel') }}|{{ __('Save') }}"
                                />
                            @endcanAction
                        </div>
                    </x-slot:label>
                </x-select.styled>
            </div>
            <x-number
                x-bind:readonly="!isEditing"
                :label="__('Budget')"
                wire:model="task.budget"
                step="0.01"
            />
            <x-input
                x-bind:readonly="!isEditing"
                :label="__('Time Budget')"
                wire:model.blur="task.time_budget"
                :corner-hint="__('Hours:Minutes')"
                placeholder="02:30"
            />
            <div x-cloak x-show="$wire.task.id">
                <x-input
                    readonly
                    :label="__('Booked Time')"
                    wire:model="task.booked_time"
                    :corner-hint="__('Hours:Minutes')"
                />
            </div>
        @show
    </div>
</div>
