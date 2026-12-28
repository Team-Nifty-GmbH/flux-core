<?php

namespace FluxErp\Livewire\Accounting;

use FluxErp\Actions\PaymentRun\CreatePaymentRun;
use FluxErp\Actions\PaymentRun\DeletePaymentRun;
use FluxErp\Enums\PaymentRunTypeEnum;
use FluxErp\Enums\SepaMandateTypeEnum;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\PaymentRun;
use FluxErp\Rules\Numeric;
use FluxErp\States\PaymentRun\Open;
use FluxErp\Traits\Livewire\Actions;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Spatie\Permission\Exceptions\UnauthorizedException;
use function Illuminate\Support\enum_value;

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
            fn (Order $order) => $this->hasPayableBankDetails($order)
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
                'currency_id' => $order->currency_id,
                'tenant_id' => $order->tenant_id,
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
                'amount' => $amount = $this->calculateAmount($order),
                'awv_hint' => PaymentRun::exceedsAwvThreshold($amount),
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
        $this->updatedOrders(data_get($this->orders, $orderId . '.amount'), $orderId . '.amount');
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
        $this->updatedOrders(data_get($this->orders, $orderId . '.amount'), $orderId . '.amount');
    }

    #[Renderless]
    public function cancel(): void
    {
        $this->redirectRoute('accounting.money-transfer', navigate: true);
    }

    #[Renderless]
    public function createPaymentRun(): void
    {
        try {
            Validator::validate($this->orders, ['*.amount' => ['required', app(Numeric::class)]]);
        } catch (ValidationException $e) {
            exception_to_notifications($e, $this);

            return;
        }

        $paymentRunTypeEnum = PaymentRunTypeEnum::from($this->paymentRunTypeEnum);

        // payability and the foreign split are decided here, never from the client payload
        $payableOrders = resolve_static(Order::class, 'query')
            ->whereKey(array_keys($this->orders))
            ->with([
                'currency:id,iso',
                'bankCountry:id,iso_alpha2',
                'contactBankConnection',
                'contactBankConnection.bankCountry:id,iso_alpha2',
            ])
            ->get()
            ->filter(fn (Order $order) => $this->hasPayableBankDetails($order))
            ->keyBy('id');

        if ($payableOrders->isEmpty()) {
            $this->toast()
                ->warning(__('No order with bank details left to pay'))
                ->send();

            return;
        }

        // A run holds the orders of one tenant in one currency, direct debits of one mandate type
        $groupedPayments = collect($this->orders)
            ->only($payableOrders->keys()->all())
            ->map(fn (array $order, int $orderId) => [
                'order_id' => $orderId,
                'amount' => bcmul(
                    bcabs(bcround(data_get($order, 'amount'), 2)),
                    data_get($order, 'multiplier')
                ),
                'type' => $paymentRunTypeEnum === PaymentRunTypeEnum::DirectDebit
                    ? enum_value(data_get($order, 'type'))
                    : null,
                'payment_run_type' => $paymentRunTypeEnum !== PaymentRunTypeEnum::DirectDebit
                    && $payableOrders->get($orderId)->requiresForeignTransfer()
                        ? PaymentRunTypeEnum::ForeignTransfer->value
                        : $paymentRunTypeEnum->value,
                'tenant_id' => $payableOrders->get($orderId)->tenant_id,
                'currency_id' => $payableOrders->get($orderId)->currency_id,
            ])
            ->groupBy(fn (array $payment): string => implode('-', [
                $payment['tenant_id'],
                $payment['currency_id'],
                $payment['payment_run_type'],
                $payment['type'],
            ]))
            ->toArray();

        $paymentRuns = [];
        foreach ($groupedPayments as $payments) {
            try {
                $paymentRuns[] = CreatePaymentRun::make([
                    'state' => Open::$name,
                    'payment_run_type_enum' => PaymentRunTypeEnum::from(data_get($payments, '0.payment_run_type')),
                    'sepa_mandate_type_enum' => $paymentRunTypeEnum === PaymentRunTypeEnum::DirectDebit
                        ? SepaMandateTypeEnum::tryFrom((string) data_get($payments, '0.type')) ?? SepaMandateTypeEnum::BASIC
                        : null,
                    'orders' => $payments,
                ])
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

    public function updatedOrders(mixed $value, ?string $key = null): void
    {
        if (! $key || ! str_ends_with($key, '.amount') || ! data_get($this->orders, Str::before($key, '.'))) {
            return;
        }

        data_set(
            $this->orders,
            Str::before($key, '.') . '.awv_hint',
            PaymentRun::exceedsAwvThreshold(
                Validator::make(['amount' => $value], ['amount' => app(Numeric::class)])->passes() ? $value : 0
            )
        );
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
            && $order->payment_discount_target_date->greaterThanOrEqualTo(today())
            && $order->balance_due_discount
        ) {
            $amount = $order->balance_due_discount;
        }

        return bcabs(bcround($amount, 2));
    }

    protected function hasPayableBankDetails(Order $order): bool
    {
        $bankDetails = $order->payeeBankDetails();

        // a SEPA direct debit can only collect from an IBAN
        return data_get($bankDetails, 'iban')
            || (
                $this->paymentRunTypeEnum !== PaymentRunTypeEnum::DirectDebit->value
                && data_get($bankDetails, 'account_number')
            );
    }
}
