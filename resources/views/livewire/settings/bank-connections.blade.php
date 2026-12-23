<x-modal
    id="bank-connection-modal"
    class="flex flex-col gap-4"
    :title="__('Bank Connection')"
>
    <div class="flex flex-col gap-4">
        <x-input wire:model="bankConnection.name" :label="__('Name')" />
        <x-select.styled
            :label="__('Currency')"
            wire:model="bankConnection.currency_id"
            required
            select="label:name|value:id"
            :options="$currencies"
        />
        <x-select.styled
            :label="__('Ledger Account')"
            wire:model="bankConnection.ledger_account_id"
            select="label:name|value:id|description:number"
            unfiltered
            :request="[
                'url' => route('search', \FluxErp\Models\LedgerAccount::class),
                'method' => 'POST',
                'params' => [
                    'where' => [
                        [
                            'ledger_account_type_enum',
                            '=',
                            \FluxErp\Enums\LedgerAccountTypeEnum::Asset,
                        ],
                    ],
                ],
            ]"
        />
        <x-input
            wire:model="bankConnection.account_holder"
            :label="__('Account Holder')"
        />
        <x-input
            x-bind:disabled="$wire.bankConnection.id"
            wire:model="bankConnection.iban"
            :label="__('IBAN')"
        />
        <x-input wire:model="bankConnection.bic" :label="__('BIC')" />
        <x-input
            wire:model="bankConnection.bank_name"
            :label="__('Bank Name')"
        />
        <x-number
            wire:model="bankConnection.credit_limit"
            :label="__('Credit Limit')"
            :min="0"
            step="1"
        />
        <x-toggle wire:model="bankConnection.is_active" :label="__('Active')" />
        <x-toggle
            wire:model="bankConnection.is_virtual"
            :label="__('Is Virtual')"
        />
        <x-toggle
            wire:model="bankConnection.is_cash_book"
            :label="__('Cash book')"
            :hint="__('Bookings can no longer be changed or deleted, only corrected by a counter booking.')"
        />
        <x-toggle
            wire:model="bankConnection.is_shown_on_documents"
            :label="__('Show on documents')"
        />
        <x-number
            wire:model="bankConnection.sort_number"
            :label="__('Order on documents')"
            :min="0"
            step="1"
        />
    </div>
    <x-slot:footer>
        <x-button
            color="secondary"
            light
            :text="__('Cancel')"
            x-on:click="$tsui.close.modal('bank-connection-modal')"
        />
        <x-button
            :text="__('Save')"
            color="indigo"
            x-on:click="
                $wire.save().then((success) => {
                    if (success) $tsui.close.modal('bank-connection-modal');
                })
            "
        />
    </x-slot:footer>
</x-modal>
