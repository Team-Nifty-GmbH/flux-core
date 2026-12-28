<div>
    <x-modal
        :id="$workTimeSurchargeTypeForm->modalName()"
        :title="__('Work Time Surcharge Type')"
    >
        <div class="flex flex-col gap-4">
            <x-input
                wire:model="workTimeSurchargeTypeForm.name"
                :label="__('Name')"
                required
            />

            <x-select.styled
                wire:model.live="workTimeSurchargeTypeForm.surcharge_type_enum"
                :label="__('Surcharge Type')"
                required
                select="label:label|value:value"
                :options="\FluxErp\Enums\SurchargeTypeEnum::valuesLocalized()"
            />

            <x-number
                wire:model="workTimeSurchargeTypeForm.percentage"
                :label="__('Percentage')"
                step="0.01"
                min="0"
                suffix="%"
                required
            />

            <div
                class="grid grid-cols-2 gap-4"
                x-show="
                    $wire.workTimeSurchargeTypeForm.surcharge_type_enum ===
                    'date'
                "
                x-cloak
            >
                <x-number
                    wire:model="workTimeSurchargeTypeForm.month"
                    min="1"
                    max="12"
                    :label="__('Month')"
                />
                <x-number
                    wire:model="workTimeSurchargeTypeForm.day"
                    min="1"
                    max="31"
                    :label="__('Day')"
                />
            </div>

            <div class="grid grid-cols-2 gap-4">
                <x-time
                    wire:model="workTimeSurchargeTypeForm.time_from"
                    format="24"
                    :label="__('From')"
                />
                <x-time
                    wire:model="workTimeSurchargeTypeForm.time_to"
                    format="24"
                    :label="__('Until')"
                    :hint="__('Leave both empty for the whole day. 20:00 until 06:00 runs over midnight.')"
                />
            </div>

            <x-input
                wire:model="workTimeSurchargeTypeForm.code"
                :label="__('Wage Type Code')"
                :hint="__('Optional, e.g. the wage type of your payroll software')"
            />

            <x-toggle
                wire:model="workTimeSurchargeTypeForm.is_tax_free"
                :label="__('Tax Free (Sunday, Holiday, Night)')"
            />

            <x-toggle
                wire:model="workTimeSurchargeTypeForm.is_active"
                :label="__('Is Active')"
            />
        </div>

        <x-slot:footer>
            <x-button
                :text="__('Cancel')"
                color="secondary"
                flat
                x-on:click="$tsui.close.modal('{{ $workTimeSurchargeTypeForm->modalName() }}')"
            />
            <x-button
                :text="__('Save')"
                color="primary"
                x-on:click="$wire.save().then((success) => { if(success) $tsui.close.modal('{{ $workTimeSurchargeTypeForm->modalName() }}') })"
            />
        </x-slot:footer>
    </x-modal>
</div>
