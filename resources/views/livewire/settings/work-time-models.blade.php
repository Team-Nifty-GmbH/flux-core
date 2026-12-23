<div>
    <x-modal
        :id="$workTimeModelForm->modalName()"
        size="xl"
        :title="__('Work Time Model')"
    >
        <div class="flex flex-col gap-4">
            <x-input
                wire:model="workTimeModelForm.name"
                :label="__('Name')"
                required
            />

            <x-number
                wire:model="workTimeModelForm.annual_vacation_days"
                :label="__('Annual Vacation Days')"
                min="0"
                max="365"
                :hint="__('Default vacation days per year')"
            />

            <x-toggle
                wire:model="workTimeModelForm.has_fixed_hours"
                :label="__('Fixed Hours')"
                :hint="__('Turn off for staff paid by the hour without fixed hours. They get no target hours and no overtime.')"
            />

            <x-toggle
                wire:model="workTimeModelForm.has_flexible_work_days"
                :label="__('Flexible Work Days')"
                :hint="__('Turn on for shift work on changing days. Absences count on any day up to the work days per week, overtime is counted against the weekly hours.')"
            />

            <div
                x-show="$wire.workTimeModelForm.has_flexible_work_days"
                x-cloak
            >
                <x-number
                    wire:model="workTimeModelForm.work_days_per_week"
                    :label="__('Work Days Per Week')"
                    :hint="__('Number of working days in a standard week')"
                    min="1"
                    max="7"
                    step="1"
                />
            </div>

            <div
                x-show="$wire.workTimeModelForm.has_fixed_hours"
                x-cloak
                class="grid grid-cols-2 gap-4"
            >
                <x-number
                    wire:model="workTimeModelForm.weekly_hours"
                    :label="__('Weekly Hours')"
                    min="0"
                    max="168"
                    step="0.5"
                    :hint="__('Total hours per week')"
                    required
                />

                <x-number
                    wire:model="workTimeModelForm.cycle_weeks"
                    :label="__('Cycle Weeks')"
                    :hint="__('Number of weeks before the schedule repeats')"
                    min="1"
                    max="52"
                />

                <x-number
                    wire:model="workTimeModelForm.max_overtime_hours"
                    :label="__('Max Overtime Hours')"
                    min="0"
                    step="0.5"
                    :hint="__('Maximum overtime hours allowed')"
                />

                <x-select.styled
                    wire:model="workTimeModelForm.overtime_compensation"
                    :label="__('Overtime Compensation')"
                    required
                    select="label:label|value:value"
                    :options="\FluxErp\Enums\OvertimeCompensationEnum::valuesLocalized()"
                />
            </div>

            <x-toggle
                wire:model="workTimeModelForm.is_active"
                :label="__('Is Active')"
            />

            <x-alert color="info">
                {{ __('After creating the work time model, you will be redirected to configure the detailed schedule.') }}
            </x-alert>
        </div>

        <x-slot:footer>
            <x-button
                :text="__('Cancel')"
                color="secondary"
                flat
                x-on:click="$tsui.close.modal('{{ $workTimeModelForm->modalName() }}')"
            />
            <x-button
                :text="__('Create and Configure Schedule')"
                color="primary"
                x-on:click="
                    $wire.save().then((success) => {
                        if (success)
                            $wire.editSchedule($wire.workTimeModelForm.id);
                    })
                "
            />
        </x-slot:footer>
    </x-modal>
</div>
