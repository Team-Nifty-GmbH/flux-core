<?php

namespace FluxErp\Livewire\Accounting;

use FluxErp\Actions\PaymentRun\CreatePaymentRun;
use FluxErp\Actions\PaymentRun\DeletePaymentRun;
use FluxErp\Enums\PaymentRunTypeEnum;
use FluxErp\Enums\SepaMandateTypeEnum;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\States\PaymentRun\Open;
use FluxErp\Traits\Livewire\Actions;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Spatie\Permission\Exceptions\UnauthorizedException;

class PaymentRunPreview extends Component
{
    use Actions;

    public array $orders = [];

    #[Locked]
    public array $ordersWithoutBankDetails = [];

    #[Locked]
    public ?string $paymentRunTypeEnum = null;

    public function mount(): void
    {
        $orderIds = session()->pull('payment_run_preview_orders', []);
        $paymentRunTypeEnum = session()->pull('payment_run_type_enum');
        $this->paymentRunTypeEnum = $paymentRunTypeEnum instanceof PaymentRunTypeEnum
            ? $paymentRunTypeEnum->value
            : $paymentRunTypeEnum;

        if (! $orderIds || ! $this->paymentRunTypeEnum) {
            $this->redirectRoute('accounting.money-transfer', navigate: true);

            return;
        }

        $orders = resolve_static(Order::class, 'query')
            ->whereKey($orderIds)
            ->with([
                'contact',
                'addressInvoice',
                'orderType',
                'currency',
                'bankCountry:id,iso_alpha2',
                'contactBankConnection',
                'contactBankConnection.bankCountry:id,iso_alpha2',
                'contactBankConnection.sepaMandates' => function (HasMany $query): void {
                    $query->select(['id', 'contact_bank_connection_id', 'sepa_mandate_type_enum'])
                        ->whereNotNull('signed_date');
                },
            ])
            ->get()
            ->keyBy('id');

        [$orders, $ordersWithoutBankDetails] = $orders->partition(
            fn (Order $order) => data_get($order->payeeBankDetails(), 'iban')
                || data_get($order->payeeBankDetails(), 'account_number')
        );

        $this->ordersWithoutBankDetails = $ordersWithoutBankDetails
            ->map(fn (Order $order) => [
                'id' => $order->getKey(),
                'invoice_number' => $order->invoice_number,
                'contact_name' => $order->contact?->name,
                'address_name' => $order->addressInvoice?->name,
            ])
            ->toArray();

        $this->orders = $orders
            ->map(fn (Order $order) => [
                'id' => $order->getKey(),
                'invoice_number' => $order->invoice_number,
                'contact_name' => $order->contact?->name,
                'address_name' => $order->addressInvoice?->name,
                'total_gross_price' => $order->total_gross_price,
                'balance' => $order->balance,
                'balance_due_discount' => $order->balance_due_discount,
                'payment_discount_target_date' => $order->payment_discount_target_date?->format('Y-m-d'),
                'payment_discount_percent' => $order->payment_discount_percent,
                'currency_iso' => $order->currency?->iso
                    ?? resolve_static(Currency::class, 'default')?->iso,
                'amount' => $this->calculateAmount($order),
                'multiplier' => bccomp($order->balance, 0),
                'type' => $order->contactBankConnection?->sepaMandates->last()?->sepa_mandate_type_enum ?? null,
                'is_foreign' => $order->requiresForeignTransfer(),
                'bank_details' => $order->payeeBankDetails(),
            ])
            ->toArray();
    }

    public function render(): View
    {
        return view('flux::livewire.accounting.payment-run-preview');
    }

    #[Renderless]
    public function applyBalance(int $orderId): void
    {
        if (! data_get($this->orders, $orderId)) {
            return;
        }

        data_set(
            $this->orders,
            $orderId . '.amount',
            bcabs(
                bcround(
                    data_get($this->orders, $orderId . '.balance') ?? 0,
                    2
                )
            )
        );
        data_set($this->orders, $orderId . '.uses_discount', false);
    }

    #[Renderless]
    public function applyDiscount(int $orderId): void
    {
        if (! data_get($this->orders, $orderId)
            || ! data_get($this->orders, $orderId . '.balance_due_discount')
            || ! data_get($this->orders, $orderId . '.payment_discount_percent')
        ) {
            return;
        }

        data_set(
            $this->orders,
            $orderId . '.amount',
            bcabs(
                bcround(
                    data_get($this->orders, $orderId . '.balance_due_discount'),
                    2
                )
            )
        );
        data_set($this->orders, $orderId . '.uses_discount', true);
    }

    #[Renderless]
    public function cancel(): void
    {
        $this->redirectRoute('accounting.money-transfer', navigate: true);
    }

    #[Renderless]
    public function createPaymentRun(): void
    {
        $paymentRunTypeEnum = PaymentRunTypeEnum::from($this->paymentRunTypeEnum);

        $orderPayments = collect($this->orders)
            ->map(fn (array $order, int $orderId) => [
                'order_id' => $orderId,
                'amount' => bcmul(
                    bcabs(bcround(data_get($order, 'amount'), 2)),
                    data_get($order, 'multiplier')
                ),
                'type' => data_get($order, 'type', '__NO_TYPE__'),
            ])
            ->values();

        $groupedPayments = $paymentRunTypeEnum === PaymentRunTypeEnum::DirectDebit
            ? $orderPayments->groupBy('type')
                ->map(fn ($payments, $type) => [
                    'payment_run_type_enum' => $paymentRunTypeEnum,
                    'sepa_mandate_type_enum' => SepaMandateTypeEnum::tryFrom($type) ?? SepaMandateTypeEnum::BASIC,
                    'orders' => $payments->toArray(),
                ])
            : $orderPayments
                ->groupBy(fn (array $payment) => data_get($this->orders, $payment['order_id'] . '.is_foreign')
                    ? PaymentRunTypeEnum::ForeignTransfer->value
                    : $paymentRunTypeEnum->value
                )
                ->map(fn ($payments, $type) => [
                    'payment_run_type_enum' => PaymentRunTypeEnum::from($type),
                    'sepa_mandate_type_enum' => null,
                    'orders' => $payments->toArray(),
                ]);

        $paymentRuns = [];
        foreach ($groupedPayments as $paymentRunData) {
            try {
                $paymentRuns[] = CreatePaymentRun::make(array_merge(['state' => Open::$name], $paymentRunData))
                    ->checkPermission()
                    ->validate()
                    ->execute();

                $this->toast()
                    ->success(__(':model created', ['model' => __('Payment Run')]))
                    ->send();
            } catch (ValidationException|UnauthorizedException $e) {
                exception_to_notifications($e, $this);

                foreach ($paymentRuns as $paymentRun) {
                    try {
                        DeletePaymentRun::make(['id' => $paymentRun->getKey()])
                            ->validate()
                            ->execute();
                    } catch (ValidationException $e) {
                        exception_to_notifications($e, $this);
                    }
                }

                return;
            }
        }

        $this->redirectRoute('accounting.payment-runs', navigate: true);
    }

    #[Renderless]
    public function removeOrder(int $orderId): void
    {
        unset($this->orders[$orderId]);

        if (! $this->orders) {
            $this->redirectRoute('accounting.money-transfer', navigate: true);
        }
    }

    protected function calculateAmount(Order $order): string
    {
        $amount = $order->balance;

        if ($order->payment_discount_target_date
            && $order->payment_discount_target_date->greaterThanOrEqualTo(now()->endOfDay())
            && $order->balance_due_discount
        ) {
            $amount = $order->balance_due_discount;
        }

        return bcabs(bcround($amount, 2));
    }
}
