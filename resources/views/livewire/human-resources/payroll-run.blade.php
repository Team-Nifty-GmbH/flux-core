@php
    $isOpen = $payrollRunForm->state === \FluxErp\Enums\PayrollRunStateEnum::Open->value;
@endphp

<div class="flex flex-col gap-6">
    <div
        class="flex flex-col gap-4 md:flex-row md:items-center md:justify-between"
    >
        <div>
            <h1 class="text-2xl font-bold text-gray-900 dark:text-gray-50">
                {{ __('Payroll Run') }} {{ \Illuminate\Support\Carbon::parse($payrollRunForm->period)->translatedFormat('F Y') }}
            </h1>
            <div
                class="mt-2 flex flex-wrap items-center gap-4 text-sm text-gray-500 dark:text-gray-400"
            >
                <span>{{ $tenantName }}</span>
                <x-badge
                    :text="__(\Illuminate\Support\Str::headline($payrollRunForm->state))"
                    :color="$isOpen ? 'amber' : 'emerald'"
                />
                @if ($payrollRunForm->closed_at)
                    <span>
                        {{ __('Closed At') }}: {{ \Illuminate\Support\Carbon::parse($payrollRunForm->closed_at)->locale(app()->getLocale())->isoFormat('L LT') }}
                    </span>
                @endif

                @if ($payrollRunForm->exported_at)
                    <span>
                        {{ __('Exported At') }}: {{ \Illuminate\Support\Carbon::parse($payrollRunForm->exported_at)->locale(app()->getLocale())->isoFormat('L LT') }}
                    </span>
                @endif
            </div>
        </div>
        @if ($isOpen)
            <div class="flex flex-wrap gap-2">
                <x-button
                    :text="__('Delete')"
                    color="red"
                    flat
                    icon="trash"
                    wire:click="delete()"
                    wire:flux-confirm.type.error="{{ __('wire:confirm.delete', ['model' => __('Payroll Run')]) }}"
                />
                <x-button
                    :text="__('Recalculate')"
                    color="secondary"
                    light
                    icon="arrow-path"
                    wire:click="recalculate()"
                />
                <x-button
                    :text="__('Close payroll run')"
                    color="primary"
                    icon="lock-closed"
                    wire:click="close()"
                    wire:flux-confirm.type.warning="{{ __('Close payroll run?|A closed payroll run can no longer be recalculated or deleted. It can be reopened until it is exported.|Cancel|Close payroll run') }}"
                />
            </div>
        @elseif (! $payrollRunForm->exported_at)
            <x-button
                :text="__('Reopen payroll run')"
                color="secondary"
                light
                icon="lock-open"
                wire:click="reopen()"
                wire:flux-confirm.type.warning="{{ __('Reopen payroll run?|The absences are taken again when the payroll run is closed.|Cancel|Reopen payroll run') }}"
            />
        @endif
    </div>

    <p class="text-sm text-gray-500 dark:text-gray-400">
        {{ __('Amounts are taken for the whole month. Joining or leaving within the month and salary components starting or ending within it are not prorated, the payroll service does that from the dates.') }}
    </p>

    @unless ($isOpen)
        <x-card :header="__('Export')">
            <div class="flex flex-col gap-4">
                @if ($payrollTargets)
                    <div class="flex flex-col gap-4 sm:flex-row sm:items-end">
                        <div class="sm:w-72">
                            <x-select.native
                                wire:model="payrollTarget"
                                :label="__('Payroll Target')"
                                select="label:label|value:value"
                                :options="$payrollTargets"
                            />
                        </div>
                        <x-button
                            :text="__('Export')"
                            color="primary"
                            icon="arrow-down-tray"
                            wire:click="export()"
                        />
                    </div>
                @else
                    <div class="flex flex-col gap-4 sm:flex-row sm:items-end">
                        <x-button
                            :text="__('Export')"
                            color="primary"
                            icon="arrow-down-tray"
                            disabled
                        />
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            {{ __('No payroll target is installed. Install a payroll package to export the run.') }}
                        </p>
                    </div>
                @endif

                @if ($exports)
                    <ul
                        class="dark:divide-secondary-700 dark:border-secondary-700 divide-y divide-gray-100 border-t border-gray-100"
                    >
                        @foreach ($exports as $export)
                            <li
                                class="flex items-center justify-between gap-4 py-2 text-sm"
                                wire:key="payroll-run-export-{{ $export['id'] }}"
                            >
                                <span class="truncate">
                                    {{ $export['file_name'] }}
                                </span>
                                <div class="flex items-center gap-4">
                                    <span
                                        class="text-gray-500 tabular-nums dark:text-gray-400"
                                    >
                                        {{ \Illuminate\Support\Carbon::parse($export['created_at'])->locale(app()->getLocale())->isoFormat('L LT') }}
                                    </span>
                                    <x-button
                                        :text="__('Download')"
                                        color="secondary"
                                        flat
                                        sm
                                        icon="arrow-down-tray"
                                        wire:click="download({{ $export['id'] }})"
                                    />
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </x-card>
    @endunless

    @if ($absences)
        <x-card :header="__('Absences')">
            <ul
                class="dark:divide-secondary-700 divide-y divide-gray-100 text-sm"
            >
                @foreach ($absences as $absence)
                    <li
                        class="flex flex-wrap items-center justify-between gap-4 py-2"
                        wire:key="payroll-run-absence-{{ $absence['id'] }}"
                    >
                        <span>
                            {{ $absence['employee'] }} · {{ $absence['absence_type'] }}
                        </span>
                        <span
                            class="text-gray-500 tabular-nums dark:text-gray-400"
                        >
                            {{
                                __(':from until :to, :days days, :hours hours', [
                                    'from' => \Illuminate\Support\Carbon::parse($absence['date_from'])->locale(app()->getLocale())->isoFormat('L'),
                                    'to' => \Illuminate\Support\Carbon::parse($absence['date_to'])->locale(app()->getLocale())->isoFormat('L'),
                                    'days' => $absence['days'],
                                    'hours' => $absence['hours'],
                                ])
                            }}
                        </span>
                    </li>
                @endforeach
            </ul>
        </x-card>
    @endif

    <livewire:payroll-run.payroll-run-lines
        :payroll-run-id="$payrollRunForm->id"
        wire:key="payroll-run-lines-{{ $payrollRunForm->id }}"
    />
</div>
