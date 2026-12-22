{{ $this->renderCreateDocumentsModal() }}
<x-modal id="edit-sepa-mandate-modal">
    <div class="flex flex-col gap-4">
        <x-select.styled
            wire:model="sepaMandate.contact_bank_connection_id"
            :label="__('Bank connection')"
            select="label:iban|value:id|description:bank_name"
            :options="$contactBankConnections"
        />
        <x-date
            wire:model="sepaMandate.signed_date"
            :label="__('Signed Date')"
            :without-time="true"
        />
        <div x-cloak x-show="!$wire.sepaMandate.id" class="flex flex-col gap-4">
            <x-select.styled
                wire:model="sepaMandate.tenant_id"
                required
                :label="__('Tenant')"
                select="label:name|value:id"
                :options="$tenants"
            />
            <x-select.styled
                wire:model="sepaMandate.sepa_mandate_type_enum"
                required
                :label="__('Type')"
                :options="\FluxErp\Enums\SepaMandateTypeEnum::valuesLocalized()"
            />
            <x-input
                wire:model="sepaMandate.mandate_reference_number"
                :label="__('Mandate Reference Number')"
                :hint="__('Leave empty to generate a new :attribute.', ['attribute' => __('Mandate Reference Number')])"
            />
        </div>
        <x-flux::features.media.upload-form-object
            :label="__('Signed Sepa Mandate')"
            wire:model="signedMandate"
            :multiple="false"
            accept="application/pdf, image/jpeg, image/png, image/svg+xml"
        />
    </div>
    <x-slot:footer>
        <x-button
            color="secondary"
            light
            x-on:click="$tsui.close.modal('edit-sepa-mandate-modal')"
            :text="__('Cancel')"
        />
        <x-button
            x-on:click="
                $wire.save().then((success) => {
                    if (success) $tsui.close.modal('edit-sepa-mandate-modal');
                })
            "
            primary
            :text="__('Save')"
        />
    </x-slot:footer>
</x-modal>
