<div>
    <x-modal id="edit-contact-bank-connection">
        <x-flux::bank-code-labels class="flex flex-col gap-1.5">
            <x-input
                wire:model="contactBankConnection.iban"
                :label="__('IBAN')"
            />
            <x-input
                wire:model="contactBankConnection.bic"
                :label="__('BIC')"
            />
            <x-input
                wire:model="contactBankConnection.account_number"
                :label="__('Account number')"
            />
            <x-input wire:model="contactBankConnection.bank_code">
                <x-slot:label>
                    <x-label
                        :label="__('Bank code')"
                        x-text="
                            bankCodeLabel(
                                $wire.contactBankConnection.bank_country_id,
                            )
                        "
                    />
                </x-slot:label>
            </x-input>
            <x-select.styled
                wire:model="contactBankConnection.bank_country_id"
                :label="__('Bank country')"
                select="label:name|value:id"
                unfiltered
                :request="[
                    'url' => route('search', \FluxErp\Models\Country::class),
                    'method' => 'POST',
                    'params' => [
                        'searchFields' => ['name', 'iso_alpha2', 'iso_alpha3'],
                    ],
                ]"
            />
            <x-input
                wire:model="contactBankConnection.bank_name"
                :label="__('Bank name')"
            />
            <x-input
                wire:model="contactBankConnection.account_holder"
                :label="__('Account holder')"
            />
        </x-flux::bank-code-labels>
        <x-slot:footer>
            <x-button
                color="secondary"
                light
                x-on:click="$tsui.close.modal('edit-contact-bank-connection')"
                :text="__('Cancel')"
            />
            <x-button
                color="primary"
                x-on:click="
                    $wire.save().then((success) => {
                        if (success)
                            $tsui.close.modal('edit-contact-bank-connection');
                    })
                "
                primary
                :text="__('Save')"
            />
        </x-slot:footer>
    </x-modal>
</div>
