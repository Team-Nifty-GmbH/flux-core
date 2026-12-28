<x-modal :id="$payrollRunForm->modalName()" :title="__('Payroll Run')">
    <div class="flex flex-col gap-4">
        <x-select.native
            wire:model="payrollRunForm.tenant_id"
            :label="__('Tenant')"
            select="label:name|value:id"
            :options="$tenants"
            required
        />
        <x-date
            wire:model="payrollRunForm.period"
            :label="__('Month')"
            :hint="__('The run covers the whole month and takes the salaries due in it.')"
            month-year-only
            required
        />
    </div>
    <x-slot:footer>
        <x-button
            :text="__('Cancel')"
            color="secondary"
            flat
            x-on:click="$tsui.close.modal('{{ $payrollRunForm->modalName() }}')"
        />
        <x-button
            :text="__('Create')"
            color="primary"
            x-on:click="$wire.save().then((success) => { if(success) $tsui.close.modal('{{ $payrollRunForm->modalName() }}') })"
        />
    </x-slot:footer>
</x-modal>
