<div>
    <x-modal
        id="employee-change-request-modal"
        :title="__('Request change')"
        size="4xl"
    >
        <div class="space-y-6">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ __('Your changes take effect once HR approves them.') }}
            </p>
            <section class="space-y-4">
                <h3
                    class="text-sm font-semibold text-gray-900 dark:text-gray-100"
                >
                    {{ __('Personal Information') }}
                </h3>
                <div class="grid grid-cols-1 gap-x-4 gap-y-4 sm:grid-cols-2">
                    <x-select.styled
                        :label="__('Salutation')"
                        wire:model="proposal.salutation"
                        :options="resolve_static(\FluxErp\Enums\SalutationEnum::class, 'valuesLocalized')"
                    />
                    <div class="hidden sm:block"></div>
                    <x-input
                        :label="__('Firstname')"
                        wire:model="proposal.firstname"
                    />
                    <x-input
                        :label="__('Lastname')"
                        wire:model="proposal.lastname"
                    />
                    <x-date
                        :label="__('Date Of Birth')"
                        wire:model="proposal.date_of_birth"
                    />
                    <x-input
                        :label="__('Place Of Birth')"
                        wire:model="proposal.place_of_birth"
                    />
                    <x-input
                        :label="__('Nationality')"
                        wire:model="proposal.nationality"
                    />
                    <x-input
                        :label="__('Confession')"
                        wire:model="proposal.confession"
                    />
                    <x-number
                        min="0"
                        :label="__('Number Of Children')"
                        wire:model="proposal.number_of_children"
                    />
                </div>
            </section>
            <section class="space-y-4">
                <h3
                    class="text-sm font-semibold text-gray-900 dark:text-gray-100"
                >
                    {{ __('Address') }}
                </h3>
                <div class="grid grid-cols-1 gap-x-4 gap-y-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <x-input
                            :label="__('Street')"
                            wire:model="proposal.street"
                        />
                    </div>
                    <x-input :label="__('Zip')" wire:model="proposal.zip" />
                    <x-input :label="__('City')" wire:model="proposal.city" />
                    <x-select.styled
                        wire:model="proposal.country_id"
                        :label="__('Country')"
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
                </div>
            </section>
            <section class="space-y-4">
                <h3
                    class="text-sm font-semibold text-gray-900 dark:text-gray-100"
                >
                    {{ __('Contact') }}
                </h3>
                <div class="grid grid-cols-1 gap-x-4 gap-y-4 sm:grid-cols-2">
                    <x-input :label="__('Phone')" wire:model="proposal.phone" />
                    <x-input
                        :label="__('Phone Mobile')"
                        wire:model="proposal.phone_mobile"
                    />
                    <x-input
                        :label="__('Email')"
                        type="email"
                        wire:model="proposal.email"
                    />
                </div>
            </section>
            <section class="space-y-4">
                <h3
                    class="text-sm font-semibold text-gray-900 dark:text-gray-100"
                >
                    {{ __('Government & Insurance') }}
                </h3>
                <div class="grid grid-cols-1 gap-x-4 gap-y-4 sm:grid-cols-2">
                    <x-input
                        :label="__('Social Security Number')"
                        wire:model="proposal.social_security_number"
                    />
                    <x-input
                        :label="__('Tax Identification Number')"
                        wire:model="proposal.tax_identification_number"
                    />
                    <x-input
                        :label="__('Health Insurance')"
                        wire:model="proposal.health_insurance"
                    />
                    <x-input
                        :label="__('Health Insurance Member Number')"
                        wire:model="proposal.health_insurance_member_number"
                    />
                </div>
            </section>
            <section class="space-y-4">
                <h3
                    class="text-sm font-semibold text-gray-900 dark:text-gray-100"
                >
                    {{ __('Bank Details') }}
                </h3>
                <div class="grid grid-cols-1 gap-x-4 gap-y-4 sm:grid-cols-2">
                    <x-input :label="__('Iban')" wire:model="proposal.iban" />
                    <x-input :label="__('Bic')" wire:model="proposal.bic" />
                    <x-input
                        :label="__('Account Holder')"
                        wire:model="proposal.account_holder"
                    />
                    <x-input
                        :label="__('Bank Name')"
                        wire:model="proposal.bank_name"
                    />
                </div>
            </section>
        </div>
        <x-slot:footer>
            <x-button
                :text="__('Cancel')"
                color="secondary"
                flat
                x-on:click="$tsui.close.modal('employee-change-request-modal')"
            />
            <x-button
                :text="__('Submit')"
                color="primary"
                loading="save"
                x-on:click="
                    $wire.save().then((success) => {
                        if (success) {
                            $tsui.close.modal('employee-change-request-modal');
                        }
                    })
                "
            />
        </x-slot:footer>
    </x-modal>
</div>
