<?php

namespace FluxErp\Actions\PurchaseInvoice;

use Carbon\Carbon;
use FluxErp\Actions\ContactBankConnection\CreateContactBankConnection;
use FluxErp\Actions\FluxAction;
use FluxErp\Actions\Order\CreateOrder;
use FluxErp\Actions\Order\UpdateOrder;
use FluxErp\Actions\OrderPosition\CreateOrderPosition;
use FluxErp\Actions\OrderPosition\DeleteOrderPosition;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PurchaseInvoice;
use FluxErp\Rulesets\PurchaseInvoice\CreateOrderFromPurchaseInvoiceRuleset;
use FluxErp\Traits\Action\ValidatesForeignBankAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class CreateOrderFromPurchaseInvoice extends FluxAction
{
    use ValidatesForeignBankAccount;

    public ?PurchaseInvoice $purchaseInvoice;

    public static function models(): array
    {
        return [PurchaseInvoice::class, Order::class];
    }

    protected static function getSuccessCode(): ?int
    {
        return parent::getSuccessCode() ?? Response::HTTP_CREATED;
    }

    protected function getRulesets(): string|array
    {
        return CreateOrderFromPurchaseInvoiceRuleset::class;
    }

    public function performAction(): Order
    {
        $layOutUserId = Arr::pull($this->data, 'lay_out_user_id');

        $iban = data_get($this->data, 'iban');
        $accountNumber = data_get($this->data, 'account_number');
        if (
            ! $layOutUserId
            && ($iban || $accountNumber)
            && resolve_static(ContactBankConnection::class, 'query')
                ->where('contact_id', $this->data['contact_id'])
                ->where(fn (Builder $query) => $query
                    ->when($iban, fn (Builder $query) => $query->orWhere('iban', $iban))
                    ->when($accountNumber, fn (Builder $query) => $query->orWhere(
                        fn (Builder $query) => $query
                            ->where('account_number', $accountNumber)
                            ->where('bank_code', data_get($this->data, 'bank_code'))
                    ))
                )
                ->doesntExist()
        ) {
            CreateContactBankConnection::make($this->data)
                ->validate()
                ->execute();
        }

        if (! $this->getData('payment_target_date')) {
            $this->data['payment_target_date'] = $this->getData('invoice_date');
        }

        if ($paymentTargetDate = $this->getData('payment_target_date')) {
            $this->data['payment_target'] = Carbon::parse($this->getData('invoice_date'))
                ->diffInDays(Carbon::parse($paymentTargetDate));
        }

        if ($paymentDiscountTargetDate = $this->getData('payment_discount_target_date')) {
            $this->data['payment_discount_target'] = Carbon::parse($this->getData('invoice_date'))
                ->diffInDays(Carbon::parse($paymentDiscountTargetDate));
        }

        $order = $this->getData('order_id')
            ? $this->takeOverOrder()
            : CreateOrder::make($this->data)->validate()->execute();

        foreach (data_get($this->data, 'purchase_invoice_positions', []) as $position) {
            data_forget($position, 'uuid');

            if (! is_null(data_get($position, 'total_price')) && bccomp(data_get($position, 'amount') ?? 0, 0) !== 0) {
                $position['unit_price'] = bcdiv($position['total_price'], $position['amount']);
            }

            CreateOrderPosition::make(
                array_merge(
                    $position,
                    [
                        'order_id' => $order->id,
                        'is_net' => data_get($this->data, 'is_net', true),
                    ]
                )
            )
                ->validate()
                ->execute();
        }

        $order->calculatePrices()
            ->calculatePaymentState()
            ->save();

        $invoice = $this->purchaseInvoice->getFirstMedia('purchase_invoice')->move($order, 'invoice');

        $this->purchaseInvoice->fill($this->data);
        $this->purchaseInvoice->media_id = $invoice->id;
        $this->purchaseInvoice->order_id = $order->id;
        $this->purchaseInvoice->save();

        return $order->fresh();
    }

    public function prepareForValidation(): void
    {
        $this->purchaseInvoice = resolve_static(PurchaseInvoice::class, 'query')
            ->whereKey($this->data['id'] ?? null)
            ->with('purchaseInvoicePositions')
            ->first();
        $this->data = array_merge($this->purchaseInvoice?->toArray() ?? [], $this->data);
        $this->data['invoice_date'] ??= now()->toDateString();

        if (! $this->getData('currency_id') && $contactId = $this->getData('contact_id')) {
            $this->data['currency_id'] = resolve_static(Contact::class, 'query')
                ->whereKey($contactId)
                ->value('currency_id');
        }

        $this->data['currency_id'] ??= resolve_static(Currency::class, 'default')?->getKey();

        // the invoice states the cash discount, without one on it the order must not take
        // the defaults of contact or payment type, which may even exceed the payment target
        $this->data['payment_discount_target'] ??= 0;
        $this->data['payment_discount_percent'] ??= 0;

        $this->normalizeForeignBankAccount();
    }

    protected function takeOverOrder(): Order
    {
        $order = UpdateOrder::make(
            array_merge(
                Arr::only($this->data, [
                    'currency_id',
                    'invoice_date',
                    'invoice_number',
                    'payment_discount_percent',
                    'payment_discount_target',
                    'payment_target',
                    'payment_type_id',
                ]),
                ['id' => $this->getData('order_id')]
            )
        )
            ->validate()
            ->execute();

        foreach ($order->orderPositions()->pluck('id') as $orderPositionId) {
            DeleteOrderPosition::make(['id' => $orderPositionId])
                ->validate()
                ->execute();
        }

        return $order;
    }

    protected function validateChosenOrder(int $orderId): array
    {
        $order = resolve_static(Order::class, 'query')
            ->whereKey($orderId)
            ->with('orderType:id,order_type_enum')
            ->first(['id', 'contact_id', 'order_type_id', 'tenant_id', 'invoice_number', 'is_locked']);

        $errors = [];

        if ($order->tenant_id !== $this->getData('tenant_id')
            || $order->contact_id !== $this->getData('contact_id')
        ) {
            $errors[] = 'The order must belong to the supplier of the purchase invoice.';
        }

        if (! $order->orderType?->order_type_enum?->isPurchase()) {
            $errors[] = 'The order must be a purchase order.';
        }

        if (! blank($order->invoice_number)) {
            $errors[] = 'The order is already invoiced.';
        }

        if ($order->is_locked) {
            $errors[] = 'The order is locked.';
        }

        return $errors ? ['order_id' => $errors] : [];
    }

    protected function validateData(): void
    {
        parent::validateData();

        $errors = [];

        $this->validateForeignBankAccount();

        if (
            ! data_get($this->data, 'iban')
            && ! data_get($this->data, 'account_number')
            && resolve_static(PaymentType::class, 'query')
                ->whereKey($this->data['payment_type_id'])
                ->value('requires_manual_transfer')
            && resolve_static(ContactBankConnection::class, 'query')
                ->where('contact_id', $this->data['contact_id'])
                ->doesntExist()
        ) {
            $errors += ['iban' => ['iban' => __('validation.required', ['attribute' => 'IBAN'])]];
        }

        if (! $this->purchaseInvoice?->getFirstMedia('purchase_invoice')) {
            $errors += ['purchase_invoice' => ['The purchase invoice has no attached document.']];
        }

        if ($orderId = $this->getData('order_id')) {
            $errors += $this->validateChosenOrder($orderId);
        }

        /** @var PurchaseInvoice $purchaseInvoice */
        $purchaseInvoice = resolve_static(PurchaseInvoice::class, 'query')
            ->whereKey($this->getData('id'))
            ->with([
                'purchaseInvoicePositions:id,purchase_invoice_id,vat_rate_id,total_price',
            ])
            ->first([
                'id',
                'is_net',
            ]);

        // the order rounds the tax per vat rate, some suppliers round it once over all rates
        $totalPositionGross = bcround($purchaseInvoice->calculateTotalGrossPrice(roundPerVatRate: true), 2);

        if (
            bccomp($this->getData('total_gross_price'), $totalPositionGross, 2) !== 0
            && bccomp(
                $this->getData('total_gross_price'),
                bcround($purchaseInvoice->calculateTotalGrossPrice(), 2),
                2
            ) !== 0
        ) {
            $errors += ['total_gross_price' => [
                __(
                    'The total gross :total-gross must match the sum of all position total prices :pos-total.',
                    [
                        'total-gross' => $this->getData('total_gross_price'),
                        'pos-total' => $totalPositionGross,
                    ]
                ),
            ]];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)
                ->errorBag('createOrderFromPurchaseInvoice');
        }
    }
}
