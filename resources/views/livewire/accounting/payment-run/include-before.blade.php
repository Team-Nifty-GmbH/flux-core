<x-modal id="execute-payment-run">
    <div
        class="flex flex-col gap-4 text-sm"
        x-data="{
            getRoute(order) {
                return '{{ route('orders.id', ['id' => ':id']) }}'.replace(
                    ':id',
                    order.id,
                )
            },
        }"
    >
        <div
            x-cloak
            x-show="
                $wire.paymentRunForm.payment_run_type_enum ===
                '{{ \FluxErp\Enums\PaymentRunTypeEnum::ForeignTransfer->value }}'
            "
        >
            <x-badge color="amber" sm :text="__('Foreign transfer')" />
        </div>
        <div class="grid grid-cols-1">
            <div class="max-h-96 overflow-y-auto">
                <template x-for="order in $wire.paymentRunForm.orders">
                    <x-flux::list-item class="flex justify-between" :item="[]">
                        <x-slot:value>
                            <div x-text="order.invoice_number"></div>
                        </x-slot:value>
                        <x-slot:sub-value>
                            <div
                                x-html="
                                    $nuxbe.format.money(order.pivot.amount, {
                                        colored: true,
                                    })
                                "
                            ></div>
                            <div x-text="order.address_invoice.name"></div>
                            <div
                                x-text="
                                    order.bank_details?.iban ||
                                    [
                                        order.bank_details?.account_number,
                                        order.bank_details?.bank_code,
                                        order.bank_details?.bank_country_iso,
                                        order.bank_details?.bic,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')
                                "
                            ></div>
                            <div
                                x-cloak
                                x-show="order.awv_hint"
                                class="text-xs text-amber-600 dark:text-amber-400"
                            >
                                {{ __('Check AWV reporting obligation: single payment above 50,000') }}
                            </div>
                        </x-slot:sub-value>
                        <x-slot:actions>
                            <x-button
                                x-cloak
                                x-show="
                                    !$wire.isSentToBank &&
                                    !$wire.paymentRunForm.exported_at
                                "
                                color="red"
                                :text="__('Delete')"
                                x-on:click="
                                    $wire
                                        .removeOrder(order.id)
                                        .then((closeModal) => {
                                            if (closeModal)
                                                $tsui.close.modal(
                                                    'execute-payment-run',
                                                );
                                        })
                                "
                                wire:flux-confirm.type.error="{{ __('wire:confirm.delete', ['model' => __('Payment position')]) }}"
                            />
                            <x-button
                                color="indigo"
                                :text="__('Show')"
                                href="#"
                                x-bind:href="getRoute(order)"
                            />
                        </x-slot:actions>
                    </x-flux::list-item>
                </template>
            </div>
            <div class="flex justify-end gap-1.5 pt-4">
                <div>{{ __('Total') }}</div>
                <div
                    x-html="
                        $nuxbe.format.money($wire.paymentRunForm.total_amount, {
                            colored: true,
                        })
                    "
                ></div>
            </div>
            <hr class="py-4" />
            <fieldset
                class="flex flex-col gap-6"
                x-bind:disabled="!!$wire.paymentRunForm.exported_at"
                x-bind:class="
                    $wire.paymentRunForm.exported_at &&
                    'pointer-events-none opacity-60'
                "
            >
                @section('payment-properties')
                    <x-select.styled
                        wire:model="paymentRunForm.bank_connection_id"
                        searchable
                        :label="__('Account')"
                        select="label:name|value:id|description:iban"
                        :options="$accounts"
                    />
                    <x-date
                        wire:model="paymentRunForm.instructed_execution_date"
                        :without-time="true"
                        :label="__('Execution Date')"
                        :hint="__('Day the bank should carry the order out.')"
                        :min="now()->format('Y-m-d')"
                    />
                    <div
                        x-cloak
                        x-show="
                            $wire.paymentRunForm.payment_run_type_enum ===
                            'direct_debit'
                        "
                    >
                        <x-select.styled
                            wire:model="paymentRunForm.sepa_mandate_type_enum"
                            :label="__('Direct debit type')"
                            :hint="__('BASIC works with any debtor and stays reversible for eight weeks. B2B is for business debtors only, gives them no right of return, and needs their bank to know the mandate beforehand.')"
                            :options="\FluxErp\Enums\SepaMandateTypeEnum::valuesLocalized()"
                        />
                    </div>
                    <div class="flex flex-col gap-1">
                        <x-toggle
                            wire:model="paymentRunForm.is_collective"
                            :label="__('Collective')"
                        />
                        <span class="text-xs text-gray-500 dark:text-gray-400">
                            {{ __('Send all positions to the bank as one order instead of submitting each on its own.') }}
                        </span>
                    </div>
                    <div class="flex flex-col gap-1">
                        <x-toggle
                            x-bind:disabled="
                                !$wire.paymentRunForm.is_collective
                            "
                            wire:model="paymentRunForm.is_single_booking"
                            :label="__('Single Booking')"
                        />
                        <span class="text-xs text-gray-500 dark:text-gray-400">
                            {{ __('Bank lists every position separately on the statement. Only possible together with a collective order.') }}
                        </span>
                    </div>
                    <div
                        x-cloak
                        x-show="
                            $wire.paymentRunForm.payment_run_type_enum ===
                            'money_transfer'
                        "
                    >
                        <div class="flex flex-col gap-1">
                            <x-toggle
                                wire:model="paymentRunForm.is_instant_payment"
                                :label="__('Is Instant Payment')"
                            />
                            <span
                                class="text-xs text-gray-500 dark:text-gray-400"
                            >
                                {{ __('Money reaches the recipient within seconds.') }}
                            </span>
                        </div>
                    </div>
                @show
            </fieldset>
        </div>
    </div>
    <x-slot:footer>
        <div class="flex justify-between">
            <x-button
                x-cloak
                x-show="
                    !$wire.isSentToBank && !$wire.paymentRunForm.exported_at
                "
                flat
                color="red"
                :text="__('Delete')"
                x-on:click="
                    $wire.delete().then((success) => {
                        if (success) $tsui.close.modal('execute-payment-run');
                    })
                "
                wire:flux-confirm.type.error="{{ __('wire:confirm.delete', ['model' => __('Payment Run')]) }}"
            />
            <div class="flex justify-end gap-x-2">
                <x-button
                    color="secondary"
                    light
                    :text="__('Cancel')"
                    x-on:click="$tsui.close.modal('execute-payment-run')"
                />
                <div
                    x-cloak
                    x-show="
                        $wire.paymentRunForm.payment_run_type_enum ===
                        '{{ \FluxErp\Enums\PaymentRunTypeEnum::ForeignTransfer->value }}'
                    "
                    class="flex gap-x-2"
                >
                    @stack('payment-run-foreign-transfer-actions')
                    <x-button
                        color="indigo"
                        :text="__('Download file')"
                        icon="arrow-down-tray"
                        loading="downloadForeignTransferFile"
                        wire:click="downloadForeignTransferFile()"
                    />
                    <div
                        x-cloak
                        x-show="
                            $wire.paymentRunForm.state ===
                            '{{ \FluxErp\States\PaymentRun\Pending::$name }}'
                        "
                    >
                        <x-button
                            color="emerald"
                            :text="__('Executed at bank')"
                            loading="markForeignTransferExecuted"
                            x-on:click="
                                $wire
                                    .markForeignTransferExecuted()
                                    .then((success) => {
                                        if (success)
                                            $tsui.close.modal(
                                                'execute-payment-run',
                                            );
                                    })
                            "
                            wire:flux-confirm.type.warning="{{ __('Did the bank carry out this payment run? It is closed as successful afterwards.') }}"
                        />
                    </div>
                </div>
                <div
                    x-cloak
                    x-show="
                        $wire.paymentRunForm.payment_run_type_enum !==
                        '{{ \FluxErp\Enums\PaymentRunTypeEnum::ForeignTransfer->value }}'
                    "
                    class="flex gap-x-2"
                >
                    @stack('payment-run-execute-actions')
                    <x-button
                        color="indigo"
                        :text="__('Execute Payment Run')"
                        loading="executePaymentRun"
                        x-on:click="
                            $wire.executePaymentRun().then((success) => {
                                if (success)
                                    $tsui.close.modal('execute-payment-run');
                            })
                        "
                    />
                </div>
            </div>
        </div>
    </x-slot:footer>
</x-modal>
