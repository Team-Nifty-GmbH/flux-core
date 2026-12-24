<div
    class="flex flex-col gap-1.5"
    x-init="
        $watch('$wire.fixedAsset.tenant_id', (tenantId) => {
            $tallstackuiSelect('fixed-asset-ledger-account').mergeRequestParams({
                where: [
                    [
                        'ledger_account_type_enum',
                        '=',
                        '{{ \FluxErp\Enums\LedgerAccountTypeEnum::Asset->value }}',
                    ],
                    ['tenant_id', '=', tenantId],
                ],
            });
            $tallstackuiSelect(
                'fixed-asset-depreciation-ledger-account',
            ).mergeRequestParams({
                where: [
                    [
                        'ledger_account_type_enum',
                        '=',
                        '{{ \FluxErp\Enums\LedgerAccountTypeEnum::Expense->value }}',
                    ],
                    ['tenant_id', '=', tenantId],
                ],
            });
        })
    "
>
    <div class="grid grid-cols-1 gap-1.5 md:grid-cols-2">
        <x-input wire:model="fixedAsset.name" :label="__('Name')" required />
        <x-input wire:model="fixedAsset.number" :label="__('Number')" />
    </div>
    <div class="grid grid-cols-1 gap-1.5 md:grid-cols-2">
        <div id="fixed-asset-ledger-account">
            <x-select.styled
                :label="__('Fixed Asset Account')"
                wire:model.number="fixedAsset.ledger_account_id"
                select="label:name|value:id|description:number"
                required
                unfiltered
                :request="[
                    'url' => route('search', \FluxErp\Models\LedgerAccount::class),
                    'method' => 'POST',
                    'params' => [
                        'where' => [
                            ['ledger_account_type_enum', '=', \FluxErp\Enums\LedgerAccountTypeEnum::Asset->value],
                            ['tenant_id', '=', $this->fixedAsset->tenant_id],
                        ],
                    ],
                ]"
            />
        </div>
        <div id="fixed-asset-depreciation-ledger-account">
            <x-select.styled
                :label="__('Depreciation Account')"
                wire:model.number="fixedAsset.depreciation_ledger_account_id"
                select="label:name|value:id|description:number"
                required
                unfiltered
                :request="[
                    'url' => route('search', \FluxErp\Models\LedgerAccount::class),
                    'method' => 'POST',
                    'params' => [
                        'where' => [
                            ['ledger_account_type_enum', '=', \FluxErp\Enums\LedgerAccountTypeEnum::Expense->value],
                            ['tenant_id', '=', $this->fixedAsset->tenant_id],
                        ],
                    ],
                ]"
            />
        </div>
    </div>
    <x-select.styled
        :label="__('Supplier')"
        wire:model.number="fixedAsset.contact_id"
        select="label:label|value:id"
        :request="[
            'url' => route('search', \FluxErp\Models\Contact::class),
            'method' => 'POST',
        ]"
    />
    <div class="grid grid-cols-1 gap-1.5 md:grid-cols-2">
        <x-date
            wire:model="fixedAsset.acquired_at"
            :label="__('Acquired At')"
            required
        />
        <x-date
            wire:model="fixedAsset.depreciation_starts_at"
            :label="__('Depreciation Starts At')"
        />
        <x-date
            wire:model="fixedAsset.externally_depreciated_until"
            :label="__('Depreciated Elsewhere Until')"
            :hint="__('Months up to and including this one are not booked by nuxbe. Required if the depreciation started before the current year.')"
        />
        <x-number
            wire:model="fixedAsset.opening_book_value"
            :label="__('Opening Book Value')"
            step="0.01"
            min="0"
            placeholder="0.00"
            :hint="__('Book value at the end of the last month depreciated elsewhere. Leave empty to calculate it.')"
        />
    </div>
    <div class="grid grid-cols-1 gap-1.5 md:grid-cols-3">
        <x-number
            wire:model="fixedAsset.acquisition_cost"
            :label="__('Acquisition Cost')"
            step="0.01"
            placeholder="0.00"
            :hint="__('Net amount')"
            required
        />
        <x-number
            wire:model="fixedAsset.residual_value"
            :label="__('Residual Value')"
            step="0.01"
            min="0"
            placeholder="0.00"
        />
        <x-number
            wire:model="fixedAsset.useful_life_months"
            :label="__('Useful Life In Months')"
            step="1"
            min="1"
            max="600"
            required
        />
    </div>
    <x-toggle
        wire:model="fixedAsset.is_rounded_yearly"
        :label="__('Round Yearly Depreciation To Whole Amounts')"
    />
</div>
