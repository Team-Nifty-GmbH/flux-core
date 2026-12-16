<div
    class="min-h-full"
    x-data="{
        formatter: @js(resolve_static(\FluxErp\Models\Ticket::class, 'typeScriptAttributes')),
    }"
>
    @section('header')
        <div class="flex items-center space-x-5">
            <div
                x-init="
                    $nextTick(() => {
                        $el.querySelector('img').src =
                            $wire.ticket.authenticatable.avatar_url;
                    })
                "
            >
                <x-avatar image="{{ route('icons', ['name' => 'user']) }}" />
            </div>
            <div>
                <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-50">
                    <div
                        class="opacity-40 transition-opacity hover:opacity-100"
                    >
                        <span x-text="$wire.ticket.ticket_type?.name"></span>
                        <span x-text="$wire.ticket.ticket_number"></span>
                        <span x-text="$wire.ticket.authenticatable.name"></span>
                    </div>
                    <span x-text="$wire.ticket.authenticatable.name"></span>
                </h1>
            </div>
        </div>
    @show
    <div
        class="mt-6 flex flex-col-reverse justify-end space-y-4 space-y-reverse sm:flex-row-reverse sm:justify-end sm:space-y-0 sm:space-x-3 sm:space-x-reverse md:mt-0 md:flex-row md:space-x-3"
    >
        @section('buttons')
            @canAction(\FluxErp\Actions\WorkTime\CreateWorkTime::class)
                <x-button
                    x-cloak
                    x-show="$wire.ticket.id"
                    color="secondary"
                    light
                    icon="clock"
                    x-on:click="
                    $dispatch(
                        'start-time-tracking',
                        {
                            trackable_type: '{{ morph_alias(\FluxErp\Models\Ticket::class) }}',
                            trackable_id: {{ $ticket->id }},
                            name: {{ json_encode($ticket->title) }},
                            description: {{ json_encode(strip_tags($ticket->description ?? '')) }}
                        }
                    )"
                >
                    <div class="hidden sm:block">{{ __('Track Time') }}</div>
                </x-button>
            @endcanAction
            @canAction(\FluxErp\Actions\Ticket\DeleteTicket::class)
                <x-button
                    x-cloak
                    x-show="$wire.ticket.id"
                    color="red"
                    :text="__('Delete') "
                    wire:click="delete()"
                    loading="delete()"
                    wire:flux-confirm.type.error="{{ __('wire:confirm.delete', ['model' => __('Ticket')]) }}"
                />
            @endcanAction
            <x-button
                color="indigo"
                :text="__('Save')"
                wire:click="save()"
                loading="save()"
            />
            @stack('ticket-detail-header-actions')
        @show
    </div>
    <div class="w-full pt-6 lg:col-start-1 xl:col-span-2 xl:flex xl:space-x-6">
        <section class="relative basis-10/12">
            @section('content')
                <div class="pr-6 md:flex md:space-x-12">
                    <div class="flex-1">
                        <div class="space-y-5 dark:text-gray-50">
                            <x-card class="space-y-4">
                                <x-input
                                    :label="__('Title')"
                                    wire:model="ticket.title"
                                />
                                <x-flux::editor
                                    wire:model="ticket.description"
                                    scope="ticket"
                                    :label="__('Description')"
                                />
                            </x-card>
                            @section('content.widget')
                                @if ($ticket->model_type &&
                            ($widgetComponent = resolve_static(
                                morphed_model($ticket->model_type),
                                'getLivewireComponentWidget'
                            )))
                                    <x-card>
                                        <livewire:is
                                            :component="$widgetComponent"
                                            :modelId="$ticket->model_id"
                                        />
                                    </x-card>
                                @endif

                            @show
                            <x-card>
                                <x-slot:header>
                                    <div
                                        class="flex items-center justify-between border-b px-4 py-2.5 dark:border-0"
                                    >
                                        <x-label :label="__('Attachments')" />
                                    </div>
                                </x-slot:header>
                                @section('content.attachments')
                                    <livewire:ticket.media
                                        :model-id="data_get($ticket, 'id')"
                                    />
                                @show
                            </x-card>
                            <x-card>
                                <x-flux::tabs
                                    wire:model.live="tab"
                                    :$tabs
                                    wire:ignore
                                />
                            </x-card>
                            @stack('ticket-detail-content-after')
                        </div>
                    </div>
                </div>
            @show
        </section>
        <section class="basis-2/12">
            <div class="sticky top-6 space-y-6">
                @section('details')
                    <x-card :header="__('Details')">
                        <div class="space-y-4">
                            <x-flux::state
                                wire:model="ticket.state"
                                formatters="formatter.state"
                                available="availableStates"
                            />
                            <x-select.styled
                                :disabled="! resolve_static(\FluxErp\Actions\Ticket\UpdateTicket::class, 'canPerformAction', [false])"
                                :label="__('Ticket Type')"
                                wire:model="ticket.ticket_type_id"
                                select="label:name|value:id"
                                :options="$ticketTypes"
                            />
                            <x-select.styled
                                :disabled="$ticket->id && ! resolve_static(\FluxErp\Actions\Ticket\UpdateTicket::class, 'canPerformAction', [false])"
                                multiple
                                :label="__('Assigned')"
                                wire:model="ticket.users"
                                select="label:label|value:id"
                                unfiltered
                                :request="[
                                    'url' => route('search', \FluxErp\Models\User::class),
                                    'method' => 'POST',
                                    'params' => [
                                        'with' => 'media',
                                        'where' => [
                                            [
                                                'field' => 'is_active',
                                                'operator' => '=',
                                                'value' => true,
                                            ],
                                        ],
                                    ],
                                ]"
                            />
                            <x-button
                                x-cloak
                                x-show="! $wire.ticket.users?.includes({{ auth()->id() }})"
                                class="w-full"
                                color="secondary"
                                loading="assignToMe"
                                :text="__('Assign to me')"
                                wire:click="assignToMe()"
                            />
                            <div>
                                <div
                                    class="mb-1 flex items-center justify-between"
                                >
                                    <x-label> {{ __('Author') }} </x-label>
                                    <x-toggle
                                        wire:model.live="authorTypeContact"
                                    >
                                        <x-slot:label>
                                            <span
                                                x-text="$wire.authorTypeContact ? '{{ __('Contact') }}' : '{{ __('User') }}'"
                                            ></span>
                                        </x-slot:label>
                                    </x-toggle>
                                    <div class="pl-2">
                                        <x-button
                                            color="secondary"
                                            light
                                            href="#"
                                            xs
                                            outline
                                            icon="eye"
                                            wire:navigate
                                            x-bind:class="{
                                                'cursor-not-allowed':
                                                    $wire.get(
                                                        'authorTypeContact',
                                                    ) !== true ||
                                                    !$wire.ticket
                                                        .authenticatable_id,
                                            }"
                                            x-bind:href="($wire.get('authorTypeContact') === true && $wire.ticket.authenticatable.contact_id) && '{{ route('contacts.id?', ':id') }}'.replace(':id', $wire.ticket.authenticatable.contact_id) + '?address=' + $wire.ticket.authenticatable_id"
                                        ></x-button>
                                    </div>
                                </div>
                                <div id="author-select">
                                    <x-select.styled
                                        :disabled="! resolve_static(\FluxErp\Actions\Ticket\UpdateTicket::class, 'canPerformAction', [false])"
                                        class="pb-4"
                                        wire:model.live="ticket.authenticatable_id"
                                        required
                                        select="label:label|value:id"
                                        unfiltered
                                        :request="[
                                            'url' => route('search', $ticket->authenticatable_type ?? morph_alias(\FluxErp\Models\User::class)),
                                            'method' => 'POST',
                                            'params' => [
                                                'with' => $ticket->authenticatable_type === morph_alias(\FluxErp\Models\Address::class) ? 'contact.media' : 'media',
                                                'where' => [
                                                    [
                                                        'field' => 'is_active',
                                                        'operator' => '=',
                                                        'value' => true,
                                                    ],
                                                ],
                                            ],
                                        ]"
                                    />
                                </div>
                            </div>
                        </div>
                    </x-card>
                @show
                @section('attributes')
                    <x-card>
                        <div
                            class="overflow-hidden text-sm text-ellipsis whitespace-nowrap"
                        >
                            <div class="flex gap-0.5">
                                <div class="">{{ __('Created At') }}:</div>
                                <div
                                    x-text="
                                        $nuxbe.format.datetime(
                                            $wire.ticket.created_at,
                                        )
                                    "
                                ></div>
                                <div
                                    x-text="$wire.ticket.created_by || '{{ __('Unknown') }}'"
                                ></div>
                            </div>
                            <div class="flex gap-0.5">
                                <div class="">{{ __('Updated At') }}:</div>
                                <div
                                    x-text="
                                        $nuxbe.format.datetime(
                                            $wire.ticket.updated_at,
                                        )
                                    "
                                ></div>
                                <div
                                    x-text="$wire.ticket.updated_by || '{{ __('Unknown') }}'"
                                ></div>
                            </div>
                        </div>
                    </x-card>
                @show
                @stack('ticket-detail-sidebar')
            </div>
        </section>
    </div>
</div>
