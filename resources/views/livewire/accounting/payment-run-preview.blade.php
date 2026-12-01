<div
    x-data="{
        get totalAmount() {
            return Object.values($wire.orders || {}).reduce(
                (sum, order) => sum + parseFloat(order.amount || 0),
                0,
            );
        },
    }"
>
    <x-card
        :header="__('Payment Run Preview') . ' - ' . __($this->paymentRunTypeEnum)"
    >
        <x-flux::table>
            <x-slot:header>
                <x-flux::table.head-cell>
                    {{ __('Invoice Number') }}
                </x-flux::table.head-cell>
                <x-flux::table.head-cell>
                    {{ __('Contact') }}
                </x-flux::table.head-cell>
                <x-flux::table.head-cell>
                    {{ __('Total Gross Price') }}
                </x-flux::table.head-cell>
                <x-flux::table.head-cell>
                    {{ __('Balance') }}
                </x-flux::table.head-cell>
                <x-flux::table.head-cell>
                    {{ __('Payment Amount') }}
                </x-flux::table.head-cell>
                <x-flux::table.head-cell>
                    {{ __('Actions') }}
                </x-flux::table.head-cell>
            </x-slot:header>
            <template x-for="order in $wire.orders" :key="order.id">
                <x-flux::table.row>
                    <x-flux::table.cell>
                        <div class="flex flex-col gap-1">
                            <span x-text="order.invoice_number"></span>
                            @if ($this->paymentRunTypeEnum === \FluxErp\Enums\PaymentRunTypeEnum::MoneyTransfer->value)
                                <div x-cloak x-show="order.is_foreign">
                                    <x-badge
                                        color="amber"
                                        sm
                                        :text="__('Foreign transfer')"
                                    />
                                </div>
                            @endif
                        </div>
                    </x-flux::table.cell>
                    <x-flux::table.cell>
                        <div
                            x-text="
                                order.contact_name || order.address_name || '-'
                            "
                        ></div>
                        <div
                            class="text-xs text-gray-500"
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
                    </x-flux::table.cell>
                    <x-flux::table.cell
                        x-html="
                            $nuxbe.format.money(order.total_gross_price, {
                                colored: true,
                            })
                        "
                    ></x-flux::table.cell>
                    <x-flux::table.cell>
                        <div>
                            <span
                                x-html="
                                    $nuxbe.format.money(order.balance, {
                                        colored: true,
                                    })
                                "
                            ></span>
                            <div
                                x-show="order.balance_due_discount"
                                class="text-xs text-gray-500"
                            >
                                <span
                                    x-html="
                                        $nuxbe.format.money(
                                            order.balance_due_discount,
                                            { colored: true },
                                        )
                                    "
                                ></span>
                                <span
                                    x-show="order.payment_discount_target_date"
                                >
                                    (
                                    <span
                                        x-text="
                                            $nuxbe.format.percentage(order.payment_discount_percent) +
                                                ' {{ __('until') }} ' +
                                                $nuxbe.format.date(order.payment_discount_target_date)
                                        "
                                    ></span>
                                    )
                                </span>
                            </div>
                        </div>
                    </x-flux::table.cell>
                    <x-flux::table.cell>
                        <div class="space-y-2">
                            <x-number
                                x-model="order.amount"
                                x-on:change="$wire.$commit()"
                                step="0.01"
                                class="w-24"
                            />
                            <div
                                x-cloak
                                x-show="order.awv_hint"
                                class="text-xs text-amber-600 dark:text-amber-400"
                            >
                                {{ __('Check AWV reporting obligation: single payment above 50,000') }}
                            </div>
                            <div class="flex flex-col gap-1">
                                <x-button
                                    x-show="
                                        order.balance_due_discount &&
                                        order.payment_discount_percent &&
                                        parseFloat(order.amount) !==
                                            Math.abs(
                                                parseFloat(
                                                    order.balance_due_discount,
                                                ),
                                            )
                                    "
                                    wire:click="applyDiscount(order.id)"
                                    xs
                                    color="primary"
                                    :text="__('Apply Discount Amount')"
                                />
                                <x-button
                                    x-show="
                                        parseFloat(order.amount) !==
                                        Math.abs(parseFloat(order.balance))
                                    "
                                    wire:click="applyBalance(order.id)"
                                    xs
                                    color="secondary"
                                    :text="__('Apply Balance Amount')"
                                />
                            </div>
                        </div>
                    </x-flux::table.cell>
                    <x-flux::table.cell>
                        <x-button
                            wire:click="removeOrder(order.id)"
                            color="red"
                            size="sm"
                            icon="trash"
                            :text="__('Remove')"
                        />
                    </x-flux::table.cell>
                </x-flux::table.row>
            </template>
            <x-slot:footer>
                <x-flux::table.head-cell
                    colspan="4"
                    class="text-right font-medium"
                >
                    {{ __('Total') }}:
                </x-flux::table.head-cell>
                <x-flux::table.head-cell
                    class="font-bold"
                    x-html="
                        $nuxbe.format.money(Math.abs(totalAmount), {
                            colored: true,
                        })
                    "
                ></x-flux::table.head-cell>
                <x-flux::table.head-cell></x-flux::table.head-cell>
            </x-slot:footer>
        </x-flux::table>
        @if ($ordersWithoutBankDetails)
            <div class="mt-6 flex flex-col gap-2">
                <div class="font-medium text-red-600 dark:text-red-400">
                    {{ __('Bank details missing') }}
                </div>
                <div class="text-sm text-gray-500">
                    {{ __('These orders have neither an IBAN nor an account number and are not part of the payment run.') }}
                </div>
                <ul class="text-sm">
                    @foreach ($ordersWithoutBankDetails as $orderWithoutBankDetails)
                        <li
                            wire:key="missing-bank-details-{{ $orderWithoutBankDetails['id'] }}"
                        >
                            {{ implode(' - ', array_filter([data_get($orderWithoutBankDetails, 'invoice_number'), data_get($orderWithoutBankDetails, 'contact_name') ?? data_get($orderWithoutBankDetails, 'address_name')])) }}
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
        <x-slot:footer>
            <div class="flex justify-end gap-4">
                <x-button
                    color="secondary"
                    :text="__('Cancel')"
                    wire:click="cancel()"
                />
                <x-button
                    color="primary"
                    loading="createPaymentRun"
                    :text="__('Create Payment Run')"
                    wire:click="createPaymentRun()"
                    wire:flux-confirm="{{ __('Create Payment Run|Do you really want to create the Payment Run?|Cancel|Yes') }}"
                />
            </div>
        </x-slot:footer>
    </x-card>
</div>
