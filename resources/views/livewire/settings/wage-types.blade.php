<div>
    <x-modal :id="$wageTypeForm->modalName()" :title="__('Wage Type')">
        <div class="flex flex-col gap-4">
            <x-input
                wire:model="wageTypeForm.name"
                :label="__('Name')"
                required
            />
            <x-input
                wire:model="wageTypeForm.code"
                :label="__('Code')"
                :hint="__('The wage type number in the payroll software.')"
            />
            <x-toggle
                wire:model="wageTypeForm.is_active"
                :label="__('Is Active')"
            />
        </div>

        <x-slot:footer>
            <x-button
                color="secondary"
                light
                flat
                :text="__('Cancel')"
                x-on:click="$tsui.close.modal('{{ $wageTypeForm->modalName() }}')"
            />
            <x-button
                color="primary"
                :text="__('Save')"
                x-on:click="$wire.save().then((success) => { if(success) $tsui.close.modal('{{ $wageTypeForm->modalName() }}') })"
            />
        </x-slot:footer>
    </x-modal>
</div>
