<?php

namespace FluxErp\Livewire\Order;

use Exception;
use FluxErp\Actions\Discount\DeleteDiscount;
use FluxErp\Actions\Discount\UpdateDiscount;
use FluxErp\Actions\Order\DeleteOrder;
use FluxErp\Actions\Order\ReplicateOrder;
use FluxErp\Actions\Order\ToggleLock;
use FluxErp\Actions\Order\UpdateLockedOrder;
use FluxErp\Actions\Order\UpdateOrder;
use FluxErp\Actions\OrderTransaction\CreateOrderTransaction;
use FluxErp\Actions\OrderTransaction\DeleteOrderTransaction;
use FluxErp\Actions\Schedule\UpdateSchedule;
use FluxErp\Actions\Transaction\CreateTransaction;
use FluxErp\Actions\Transaction\DeleteTransaction;
use FluxErp\Contracts\OffersPrinting;
use FluxErp\Enums\FrequenciesEnum;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Enums\SubscriptionCancellationTypeEnum;
use FluxErp\Htmlables\TabButton;
use FluxErp\Invokable\ProcessSubscriptionOrder;
use FluxErp\Livewire\Forms\DiscountForm;
use FluxErp\Livewire\Forms\OrderForm;
use FluxErp\Livewire\Forms\OrderReplicateForm;
use FluxErp\Livewire\Forms\OrderScheduleForm;
use FluxErp\Models\Address;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Discount;
use FluxErp\Models\Language;
use FluxErp\Models\Order as OrderModel;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Schedule;
use FluxErp\Models\Tenant;
use FluxErp\Models\VatRate;
use FluxErp\States\PaymentRun\Discarded;
use FluxErp\States\PaymentRun\NotSuccessful;
use FluxErp\Traits\Livewire\Actions;
use FluxErp\Traits\Livewire\CreatesDocuments;
use FluxErp\Traits\Livewire\WithTabs;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\SerializableClosure\SerializableClosure;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use TeamNiftyGmbH\DataTable\Htmlables\DataTableButton;
use Throwable;

class Order extends Component
{
    use Actions, CreatesDocuments, WithTabs;

    #[Locked]
    public ?array $activePaymentRun = null;

    public array $availableStates = [];

    public array $deliveryStates = [];

    #[Locked]
    public bool $disableReplicateModalInputs = false;

    public DiscountForm $discount;

    #[Locked]
    public bool $hasFinalInvoice = false;

    public OrderForm $order;

    public array $paymentStates = [];

    public OrderReplicateForm $replicateOrder;

    public OrderScheduleForm $schedule;

    public array $states = [];

    #[Url]
    public string $tab = 'order.order-positions';

    #[Locked]
    public string $view = 'flux::livewire.order.order';

    public function mount(?string $id = null): void
    {
        try {
            $this->getTabButton($this->tab);
        } catch (Throwable) {
            throw new NotFoundHttpException('Tab not found');
        }

        $this->fetchOrder($id);

        $orderType = resolve_static(OrderType::class, 'query')
            ->whereKey($this->order->order_type_id)
            ->first();

        $this->view = 'flux::livewire.order.' . (($value = $orderType?->order_type_enum->value) ? $value : 'order');

        $this->getAvailableStates(['payment_state', 'delivery_state', 'state']);

        if (in_array($value, [OrderTypeEnum::PurchaseSubscription->value, OrderTypeEnum::Subscription->value])) {
            $this->fillSchedule();
        }
    }

    public function render(): View
    {
        return view(
            $this->view,
            [
                'additionalModelActions' => $this->getAdditionalModelActions(),
                'priceLists' => resolve_static(PriceList::class, 'query')
                    ->get(['id', 'name'])
                    ->toArray(),
                'paymentTypes' => resolve_static(PaymentType::class, 'query')
                    ->whereHasTenant($this->order->tenant_id)
                    ->get(['id', 'name'])
                    ->toArray(),
                'orderTypes' => resolve_static(OrderType::class, 'query')
                    ->where('is_active', true)
                    ->where('is_hidden', false)
                    ->whereHasTenant($this->order->tenant_id)
                    ->ordered()
                    ->get(['id', 'name'])
                    ->toArray(),
                'languages' => resolve_static(Language::class, 'query')
                    ->get(['id', 'name'])
                    ->toArray(),
                'tenants' => resolve_static(Tenant::class, 'query')
                    ->get(['id', 'name'])
                    ->toArray(),
                'frequencies' => array_map(
                    fn ($item) => ['value' => $item, 'label' => __(Str::headline($item))],
                    array_intersect(
                        FrequenciesEnum::getBasicFrequencies(),
                        [
                            'daily',
                            'dailyAt',
                            'weekly',
                            'weeklyOn',
                            'monthly',
                            'monthlyOn',
                            'twiceMonthly',
                            'lastDayOfMonth',
                            'quarterly',
                            'quarterlyOn',
                            'yearly',
                            'yearlyOn',
                        ]
                    )
                ),
                'contactBankConnections' => resolve_static(ContactBankConnection::class, 'query')
                    ->where('contact_id', $this->order->contact_id)
                    ->get(['id', 'iban', 'account_number'])
                    ->map(fn (ContactBankConnection $connection): array => [
                        'id' => $connection->getKey(),
                        'label' => $connection->iban ?: $connection->account_number,
                    ])
                    ->toArray(),
                'vatRates' => resolve_static(VatRate::class, 'query')
                    ->where($this->order->isPurchase ? 'is_purchase' : 'is_sales', true)
                    ->where('is_tax_exemption', true)
                    ->get(['id', 'name'])
                    ->toArray(),
                'canCreateCancellationConfirmation' => $this->view === 'flux::livewire.order.'
                        . OrderTypeEnum::Subscription->value
                    && array_key_exists('cancellation-confirmation', $this->getPrintLayouts()),
            ]
        );
    }

    public function createDocuments(): void
    {
        $hadInvoiceNumber = resolve_static(OrderModel::class, 'query')
            ->whereKey($this->order->id)
            ->whereNotNull('invoice_number')
            ->exists();

        $this->createDocumentFromItems(
            resolve_static(OrderModel::class, 'query')
                ->whereKey($this->order->id)
                ->first()
        );

        $this->fetchOrder($this->order->id);

        if (
            ! $hadInvoiceNumber
            && $this->order->invoice_number
            && $this->order->parent_id
            && (
                resolve_static(OrderType::class, 'query')
                    ->whereKey($this->order->order_type_id)
                    ->value('order_type_enum')
                    ?->multiplier() ?? 1
            ) < 1
            && resolve_static(CreateTransaction::class, 'canPerformAction', [false])
            && resolve_static(CreateOrderTransaction::class, 'canPerformAction', [false])
            && resolve_static(OrderModel::class, 'query')
                ->whereKey($this->order->parent_id)
                ->where('balance', '>', 0)
                ->exists()
        ) {
            $this->dialog()
                ->question(
                    __('Even Out Balance?'),
                    __('This will subtract the gross total of this order from the parents invoice balance')
                )
                ->confirm(__('Yes'), 'evenOutBalance')
                ->cancel(__('Cancel'))
                ->send();
        }
    }

    #[Renderless]
    public function delete(): void
    {
        try {
            DeleteOrder::make($this->order->toArray())
                ->checkPermission()
                ->validate()
                ->execute();

            $this->redirect(route('orders.orders'), true);
        } catch (Exception $e) {
            exception_to_notifications($e, $this, form: $this->order);
        }
    }

    #[Renderless]
    public function deleteDiscount(Discount $discount): void
    {
        try {
            DeleteDiscount::make(['id' => $discount->id])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->discount);

            return;
        }

        $this->recalculateOrderTotals();
        $this->fetchOrder($this->order->id);
    }

    #[Renderless]
    public function editDiscount(Discount $discount): void
    {
        $this->discount->reset();
        $this->discount->fill($discount);

        $this->js(<<<'JS'
            $tsui.open.modal('edit-discount');
        JS);
    }

    #[Renderless]
    public function refreshAddress(string $type): void
    {
        if (! in_array($type, ['invoice', 'delivery'])) {
            return;
        }

        $addressKey = 'address_' . $type;

        $address = resolve_static(Address::class, 'query')
            ->with('country:id,name')
            ->whereKey(
                resolve_static(Contact::class, 'query')
                    ->whereKey($this->order->contact_id)
                    ->value($type . '_address_id')
                    ?? $this->order->{$addressKey . '_id'}
            )
            ->first();

        if ($address) {
            $addressArray = $address->toArray();

            try {
                $updatedOrder = UpdateOrder::make([
                    'id' => $this->order->id,
                    $addressKey . '_id' => $address->getKey(),
                    $addressKey => $addressArray,
                ])
                    ->checkPermission()
                    ->validate()
                    ->execute();

                $this->order->{$addressKey . '_id'} = $updatedOrder->{$addressKey . '_id'};
                $this->order->{$addressKey} = $updatedOrder->{$addressKey};
            } catch (ValidationException|UnauthorizedException $e) {
                exception_to_notifications($e, $this, form: $this->order);
            }
        }
    }

    #[Renderless]
    public function evenOutBalance(): void
    {
        $creditNote = resolve_static(OrderModel::class, 'query')
            ->whereKey($this->order->id)
            ->first(['id', 'parent_id', 'currency_id', 'order_number', 'balance']);
        $parentOrder = resolve_static(OrderModel::class, 'query')
            ->whereKey($creditNote->parent_id)
            ->first(['id', 'order_number', 'balance']);
        $amount = min(
            bcabs($creditNote->balance ?? 0),
            $parentOrder?->balance ?? 0
        );

        if (bccomp($amount, 0) !== 1) {
            return;
        }

        $bankConnectionId = resolve_static(BankConnection::class, 'query')
            ->where('is_active', true)
            ->where('is_virtual', true)
            ->where('is_cash_book', false)
            ->orderByRaw('ledger_account_id IS NOT NULL')
            ->value('id');

        if (! $bankConnectionId) {
            $this->toast()
                ->error(__('No virtual bank connection found'))
                ->send();

            return;
        }

        $createdTransactions = [];
        $createdOrderTransactions = [];

        try {
            $transaction = CreateTransaction::make([
                'bank_connection_id' => $bankConnectionId,
                'currency_id' => $creditNote->currency_id,
                'value_date' => now()->toDateString(),
                'booking_date' => now()->toDateString(),
                'amount' => $amount,
                'purpose' => __('Even out balance from :order', ['order' => $creditNote->order_number]),
            ])
                ->checkPermission()
                ->validate()
                ->execute();
            $createdTransactions[] = $transaction;

            $transactionRefund = CreateTransaction::make([
                'bank_connection_id' => $bankConnectionId,
                'currency_id' => $creditNote->currency_id,
                'value_date' => now()->toDateString(),
                'booking_date' => now()->toDateString(),
                'amount' => bcmul($amount, -1),
                'purpose' => __('Even out balance from :order', ['order' => $parentOrder->order_number]),
            ])
                ->checkPermission()
                ->validate()
                ->execute();
            $createdTransactions[] = $transactionRefund;

            $createdOrderTransactions[] = CreateOrderTransaction::make([
                'order_id' => $parentOrder->getKey(),
                'transaction_id' => $transaction->getKey(),
                'amount' => $transaction->amount,
                'is_accepted' => true,
            ])
                ->checkPermission()
                ->validate()
                ->execute();

            $createdOrderTransactions[] = CreateOrderTransaction::make([
                'order_id' => $creditNote->getKey(),
                'transaction_id' => $transactionRefund->getKey(),
                'amount' => $transactionRefund->amount,
                'is_accepted' => true,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            foreach ($createdTransactions as $createdTransaction) {
                try {
                    DeleteTransaction::make([
                        'id' => $createdTransaction->getKey(),
                    ])
                        ->validate()
                        ->execute();
                } catch (ValidationException|UnauthorizedException $cleanupException) {
                    exception_to_notifications($cleanupException, $this);
                }
            }

            foreach ($createdOrderTransactions as $createdOrderTransaction) {
                try {
                    DeleteOrderTransaction::make([
                        'pivot_id' => $createdOrderTransaction->getKey(),
                    ])
                        ->validate()
                        ->execute();
                } catch (ValidationException|UnauthorizedException $cleanupException) {
                    exception_to_notifications($cleanupException, $this);
                }
            }

            return;
        }

        $this->fetchOrder($this->order->id);
    }

    #[Renderless]
    public function fetchContactData(bool $replicate = false): void
    {
        $orderFormName = ! $replicate ? 'order' : 'replicateOrder';

        $contact = resolve_static(Contact::class, 'query')
            ->whereKey($this->{$orderFormName}->contact_id)
            ->with('mainAddress:id,contact_id')
            ->first();

        $this->{$orderFormName}->tenant_id = $contact?->getTenantId()
            ?? resolve_static(Tenant::class, 'default')->getKey();
        $this->{$orderFormName}->agent_id = $contact?->agent_id ?? $this->{$orderFormName}->agent_id;
        $this->{$orderFormName}->address_invoice_id = $contact?->invoice_address_id ?? $contact?->mainAddress?->id;
        $isPurchase = $replicate
            ? resolve_static(OrderType::class, 'query')
                ->whereKey($this->replicateOrder->order_type_id)
                ->value('order_type_enum')
                ?->isPurchase()
            : $this->order->isPurchase;
        $this->{$orderFormName}->address_delivery_id = $isPurchase
            ? null
            : $contact?->delivery_address_id ?? $contact?->mainAddress?->id;
        $this->{$orderFormName}->language_id = $contact?->mainAddress?->language_id
            ?? resolve_static(Language::class, 'default')->getKey();
        $this->{$orderFormName}->price_list_id = $contact?->price_list_id
            ?? resolve_static(PriceList::class, 'default')?->getKey();
        $this->{$orderFormName}->payment_type_id = $contact?->getPaymentTypeId((bool) $isPurchase);

        if (! $replicate) {
            $this->order->contact_bank_connection_id = $contact?->contactBankConnections()
                ->latest()
                ->value('id');
            $this->order->address_invoice = resolve_static(Address::class, 'query')
                ->whereKey($this->order->address_invoice_id)
                ->select(['id', 'company', 'firstname', 'lastname', 'zip', 'city', 'street'])
                ->first()
                ?->postal_address;
            $this->order->address_delivery = resolve_static(Address::class, 'query')
                ->whereKey($this->order->address_delivery_id)
                ->select(['id', 'company', 'firstname', 'lastname', 'zip', 'city', 'street'])
                ->first()
                ?->postal_address;
        }
    }

    public function fillSchedule(): void
    {
        $schedule = resolve_static(Schedule::class, 'query')
            ->whereRelation('orders', 'id', $this->order->id)
            ->where('class', ProcessSubscriptionOrder::class)
            ->first();

        if ($schedule) {
            $this->schedule->fill($schedule->toArray());
        } else {
            $defaultOrderType = resolve_static(OrderType::class, 'query')
                ->whereKey($this->order->order_type_id)
                ->first()
                ->order_type_enum === OrderTypeEnum::PurchaseSubscription ?
                OrderTypeEnum::Purchase->value : OrderTypeEnum::Order->value;

            $this->schedule->parameters['orderTypeId'] = resolve_static(OrderType::class, 'query')
                ->where('order_type_enum', $defaultOrderType)
                ->where('is_active', true)
                ->where('is_hidden', false)
                ->whereHasTenant($this->order->tenant_id)
                ->value('id');
        }
    }

    public function getAdditionalModelActions(): array
    {
        return [
            DataTableButton::make()
                ->text(__('Create Retoure'))
                ->color('red')
                ->when(function () {
                    return resolve_static(ReplicateOrder::class, 'canPerformAction', [false])
                        && $this->order->invoice_number
                        && resolve_static(OrderType::class, 'query')
                            ->whereKey($this->order->order_type_id)
                            ->whereIn('order_type_enum', [
                                OrderTypeEnum::Order->value,
                                OrderTypeEnum::SplitOrder->value,
                            ])
                            ->exists()
                        && resolve_static(OrderType::class, 'query')
                            ->where('order_type_enum', OrderTypeEnum::Retoure->value)
                            ->where('is_active', true)
                            ->whereHasTenant($this->order->tenant_id)
                            ->exists();
                })
                ->attributes([
                    'class' => 'w-full',
                    'wire:click' => 'replicate(\'' . OrderTypeEnum::Retoure->value . '\')',
                ]),
            DataTableButton::make()
                ->text(__('Create Refund'))
                ->color('red')
                ->when(function () {
                    return resolve_static(ReplicateOrder::class, 'canPerformAction', [false])
                        && $this->order->invoice_number
                        && resolve_static(OrderType::class, 'query')
                            ->whereKey($this->order->order_type_id)
                            ->whereIn('order_type_enum', [
                                OrderTypeEnum::Order->value,
                                OrderTypeEnum::SplitOrder->value,
                            ])
                            ->exists()
                        && resolve_static(OrderType::class, 'query')
                            ->where('order_type_enum', OrderTypeEnum::Refund->value)
                            ->where('is_active', true)
                            ->whereHasTenant($this->order->tenant_id)
                            ->exists();
                })
                ->attributes([
                    'class' => 'w-full',
                    'wire:click' => 'replicate(\'' . OrderTypeEnum::Refund->value . '\')',
                ]),
            DataTableButton::make()
                ->text(__('Create Split-Order'))
                ->icon('shopping-bag')
                ->color('indigo')
                ->when(function () {
                    return resolve_static(ReplicateOrder::class, 'canPerformAction', [false])
                        && ! $this->order->invoice_number
                        && resolve_static(OrderType::class, 'query')
                            ->whereKey($this->order->order_type_id)
                            ->where('order_type_enum', OrderTypeEnum::Order->value)
                            ->exists()
                        && resolve_static(OrderType::class, 'query')
                            ->where('order_type_enum', OrderTypeEnum::SplitOrder->value)
                            ->where('is_active', true)
                            ->where('is_hidden', false)
                            ->whereHasTenant($this->order->tenant_id)
                            ->exists();
                })
                ->attributes([
                    'class' => 'w-full',
                    'wire:click' => 'replicate(\'' . OrderTypeEnum::SplitOrder->value . '\')',
                ]),
            DataTableButton::make()
                ->text(__('New Order for Final Invoice'))
                ->icon('shopping-bag')
                ->color('indigo')
                ->when(function () {
                    return resolve_static(ReplicateOrder::class, 'canPerformAction', [false])
                        && is_null($this->order->parent_id)
                        && $this->order->invoice_number
                        && $this->hasFinalInvoice
                        && resolve_static(OrderType::class, 'query')
                            ->whereKey($this->order->order_type_id)
                            ->where('order_type_enum', OrderTypeEnum::Order->value)
                            ->exists();
                })
                ->attributes([
                    'class' => 'w-full',
                    'wire:click' => 'replicateForFinalInvoice()',
                ]),
        ];
    }

    public function getPrintLayoutOptions(): array
    {
        $orderTypeId = $this->schedule->parameters['orderTypeId'] ?? $this->order->order_type_id;

        if (! $orderTypeId) {
            return [];
        }

        $orderType = resolve_static(OrderType::class, 'query')
            ->whereKey($orderTypeId)
            ->first();

        if (! $orderType->print_layouts) {
            return [];
        }

        $tempOrder = app(OrderModel::class);
        $tempOrder->order_type_id = $orderTypeId;
        $tempOrder->orderType = $orderType;

        return array_map(
            fn (string $value) => [
                'label' => __($value),
                'value' => $value,
            ],
            array_keys($tempOrder->resolvePrintViews())
        );
    }

    public function getTabs(): array
    {
        return [
            TabButton::make('order.order-positions')
                ->text(__('Order positions'))
                ->isLivewireComponent()
                ->wireModel('order'),
            TabButton::make('order.attachments')
                ->text(__('Attachments'))
                ->isLivewireComponent()
                ->wireModel('order.id'),
            TabButton::make('order.texts')
                ->text(__('Texts'))
                ->isLivewireComponent()
                ->wireModel('order'),
            TabButton::make('order.accounting')
                ->text(__('Accounting'))
                ->isLivewireComponent()
                ->wireModel('order'),
            TabButton::make('order.comments')
                ->text(__('Comments'))
                ->isLivewireComponent()
                ->wireModel('order.id'),
            TabButton::make('order.communications')
                ->text(__('Communications'))
                ->isLivewireComponent()
                ->wireModel('order.id'),
            TabButton::make('order.related')
                ->text(__('Related processes'))
                ->isLivewireComponent()
                ->wireModel('order'),
            TabButton::make('order.activities')
                ->text(__('Activities'))
                ->isLivewireComponent()
                ->wireModel('order.id'),
        ];
    }

    #[Renderless]
    public function recalculateOrderTotals(): void
    {
        $columns = [
            'id',
            'parent_id',
            'created_from_id',
            'contact_id',
            'currency_id',
            'order_type_id',
            'price_list_id',
            'payment_discount_percent',
            'invoice_number',
        ];

        // calculatePrices() also recalculates the payment state and balance of invoiced orders
        $order = resolve_static(OrderModel::class, 'query')
            ->whereKey($this->order->id)
            ->first(array_merge($columns, ['payment_state', 'contract_total_amount', 'is_locked']));

        if ($order->is_locked) {
            return;
        }

        $order->calculatePrices()->save();

        foreach (Arr::except($order->attributesToArray(), $columns) as $key => $value) {
            if (! property_exists($this->order, $key)) {
                continue;
            }

            $this->order->{$key} = $value;
            $this->order->loadedData[$key] = $this->order->{$key};
        }
    }

    #[Renderless]
    public function reOrderDiscount(Discount $discount, int $index): bool
    {
        try {
            UpdateDiscount::make([
                'id' => $discount->id,
                'order_column' => $index + 1,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->discount);

            return false;
        }

        $this->recalculateOrderTotals();
        $this->fetchOrder($this->order->id);

        return true;
    }

    #[Renderless]
    public function replicate(?string $orderTypeEnum = null): void
    {
        if (
            resolve_static(OrderType::class, 'query')
                ->where('order_type_enum', $orderTypeEnum)
                ->where('is_active', true)
                ->exists()
            && in_array($orderTypeEnum, [OrderTypeEnum::Retoure->value, OrderTypeEnum::SplitOrder->value])) {
            $this->redirectRoute(
                'orders.create-child-order',
                [
                    'orderId' => $this->order->id,
                    'type' => $orderTypeEnum,
                ],
                navigate: true
            );

            return;
        }

        $this->replicateOrder->fill($this->order->toArray());
        $this->fetchContactData();

        if ($orderTypeEnum) {
            $this->replicateOrder->order_type_id = resolve_static(OrderType::class, 'query')
                ->where('order_type_enum', $orderTypeEnum)
                ->where('is_active', true)
                ->whereHasTenant($this->order->tenant_id)
                ->value('id');
        }

        $this->replicateOrder->order_positions = null;
        $this->replicateOrder->set_new_as_parent = false;
        $this->disableReplicateModalInputs = false;

        $this->js(<<<'JS'
            $tsui.open.modal('replicate-order');
        JS);
    }

    #[Renderless]
    public function replicateForFinalInvoice(): void
    {
        $this->replicateOrder->fill($this->order->toArray());
        $this->fetchContactData();

        $this->replicateOrder->order_positions = null;
        $this->replicateOrder->set_new_as_parent = true;
        $this->disableReplicateModalInputs = true;

        $this->js(<<<'JS'
            $tsui.open.modal('replicate-order');
        JS);
    }

    #[Renderless]
    public function save(): bool
    {
        $this->order->refreshUntouchedData();
        $this->order->address_delivery = $this->order->address_delivery ?: [];
        try {
            $action = (
                resolve_static(OrderModel::class, 'query')->whereKey($this->order->id)->value('is_locked')
                    ? UpdateLockedOrder::make($this->order->toActionData())
                    : UpdateOrder::make($this->order->toActionData())
            )
                ->checkPermission()
                ->validate();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->order);

            return false;
        }

        $action->execute();
        $this->fetchOrder($this->order->id);
        $this->getAvailableStates(['state', 'payment_state', 'delivery_state']);
        $this->toast()
            ->success(__(':model saved', ['model' => __('Order')]))
            ->send();

        return true;
    }

    #[Renderless]
    public function saveDiscount(): bool
    {
        $this->discount->model_type = morph_alias(OrderModel::class);
        $this->discount->model_id = $this->order->id;

        try {
            $this->discount->save();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->discount);

            return false;
        }

        $this->discount->reset();
        $this->recalculateOrderTotals();
        $this->fetchOrder($this->order->id);

        return true;
    }

    #[Renderless]
    public function saveReplicate(): void
    {
        try {
            $this->replicateOrder->save();
        } catch (UnauthorizedException|ValidationException $e) {
            exception_to_notifications($e, $this, form: $this->replicateOrder);

            return;
        }

        $this->redirectRoute('orders.id', ['id' => $this->replicateOrder->id], navigate: true);
    }

    #[Renderless]
    public function prefillContractTotal(): void
    {
        $schedule = resolve_static(Schedule::class, 'query')
            ->whereRelation('orders', 'orders.id', $this->order->id)
            ->where('class', ProcessSubscriptionOrder::class)
            ->first();

        if (is_null($schedule)) {
            $this->toast()
                ->warning(__('Create a schedule with an end date first.'))
                ->send();

            return;
        }

        if (! $schedule->ends_at || ! $schedule->cron_expression) {
            $this->toast()
                ->warning(__('Set an end date on the schedule first.'))
                ->send();

            return;
        }

        $cron = resolve_static(Schedule::class, 'runCron', [$schedule->cron, $schedule->cron_expression]);
        $current = $schedule->due_at?->isFuture()
            ? $schedule->due_at
            : Carbon::instance($cron->getNextRunDate(now()));
        $cycles = $current->lessThan($schedule->ends_at) ? 1 : 0;
        $limit = 10000;

        while ($cycles < $limit) {
            $current = resolve_static(Schedule::class, 'nextRunAfter', [$cron, $current]);

            if ($current->greaterThanOrEqualTo($schedule->ends_at)) {
                break;
            }

            $cycles++;
        }

        if ($cycles >= $limit) {
            $this->toast()
                ->warning(__('Too many cycles until the end date, enter the total manually.'))
                ->send();

            return;
        }

        $this->order->contract_total_amount = bcmul(
            $cycles,
            str_replace('-', '', (string) $this->order->total_gross_price ?: '0'),
            2
        );
    }

    #[Renderless]
    public function saveSchedule(): bool
    {
        $this->schedule->orders = [$this->order->id];
        $this->schedule->name = ProcessSubscriptionOrder::name();
        $this->schedule->parameters = [
            'orderId' => $this->order->id,
            'orderTypeId' => data_get($this->schedule->parameters, 'orderTypeId'),
            'printLayouts' => data_get($this->schedule->parameters, 'printLayouts'),
            'autoPrint' => data_get($this->schedule->parameters, 'autoPrint', false),
            'autoSend' => data_get($this->schedule->parameters, 'autoSend', false),
            'emailTemplateId' => data_get($this->schedule->parameters, 'emailTemplateId'),
            'cancellationNoticeValue' => data_get($this->schedule->parameters, 'cancellationNoticeValue'),
            'cancellationNoticeUnit' => data_get($this->schedule->parameters, 'cancellationNoticeUnit'),
            'minimumDurationValue' => data_get($this->schedule->parameters, 'minimumDurationValue'),
            'minimumDurationUnit' => data_get($this->schedule->parameters, 'minimumDurationUnit'),
        ];

        try {
            $this->schedule->save();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->schedule);

            return false;
        }

        return true;
    }

    #[Renderless]
    public function previewSchedule(): void
    {
        $this->schedule->nextExecutionDates = $this->schedule->getNextExecutionDates();
    }

    public function updatingScheduleCronMethodsBasic(?string $value): void
    {
        $defaults = [
            FrequenciesEnum::WeeklyOn->value => [1, '00:00'],
            FrequenciesEnum::MonthlyOn->value => [1, '00:00'],
            FrequenciesEnum::QuarterlyOn->value => [1, '00:00'],
            FrequenciesEnum::YearlyOn->value => [1, 1, '00:00'],
        ];

        if ($value === data_get($this->schedule->cron, 'methods.basic')) {
            return;
        }

        $this->schedule->cron['parameters']['basic'] = $defaults[$value] ?? [null, null, null];
    }

    #[Renderless]
    public function updatedScheduleDueAt(): void
    {
        $this->previewSchedule();
    }

    #[Renderless]
    public function updatedScheduleEndsAt(): void
    {
        $this->previewSchedule();
    }

    public function cancelSubscription(
        string $type,
        bool $generateDocument = false,
        bool $sendEmail = false
    ): bool {
        if (! $type = SubscriptionCancellationTypeEnum::tryFrom($type)) {
            return false;
        }

        $order = resolve_static(OrderModel::class, 'query')
            ->whereKey($this->order->id)
            ->first();
        $schedule = $order?->schedules()->first();

        if (! $schedule) {
            return false;
        }

        try {
            $data = ['id' => $schedule->getKey()];

            if ($type === SubscriptionCancellationTypeEnum::Immediate) {
                $data['ends_at'] = now();
                $data['is_active'] = false;
            } else {
                $data['ends_at'] = $order->calculateSubscriptionEndDate();
            }

            $schedule = UpdateSchedule::make($data)
                ->checkPermission()
                ->validate()
                ->execute();

            if ($generateDocument || $sendEmail) {
                $this->selectedPrintLayouts = [
                    'print' => [],
                    'email' => $sendEmail ? ['cancellation-confirmation'] : [],
                    'download' => [],
                    'force' => $generateDocument ? ['cancellation-confirmation'] : [],
                ];

                $this->createDocumentFromItems($order);
            }
        } catch (ValidationException|UnauthorizedException|Throwable $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->schedule->fill($schedule->toArray());

        $this->toast()
            ->success(__('Subscription cancelled successfully'))
            ->send();

        return true;
    }

    #[Renderless]
    public function saveStates(): void
    {
        try {
            UpdateLockedOrder::make([
                'id' => $this->order->id,
                'state' => $this->order->state,
                'payment_state' => $this->order->payment_state,
                'delivery_state' => $this->order->delivery_state,
            ])
                ->checkPermission()
                ->validate()
                ->execute();

            $this->getAvailableStates(['state', 'payment_state', 'delivery_state']);
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->order);
        }
    }

    public function toggleLock(): void
    {
        try {
            ToggleLock::make(['id' => $this->order->id])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->order);

            return;
        }

        $this->fetchOrder($this->order->id);
    }

    public function updatedOrderAddressDeliveryId(): void
    {
        $this->order->address_delivery = resolve_static(Address::class, 'query')
            ->whereKey($this->order->address_delivery_id)
            ->first()
            ->toArray();
    }

    public function updatedOrderAddressInvoiceId(): void
    {
        $address = resolve_static(Address::class, 'query')
            ->whereKey($this->order->address_invoice_id)
            ->with('contact')
            ->first();
        $this->order->address_invoice = $address->toArray();

        $this->order->payment_type_id = $address->contact?->getPaymentTypeId($this->order->isPurchase);
        $this->order->price_list_id = data_get($this->order->address_invoice, 'contact.price_list_id');
        $this->order->language_id = data_get($this->order->address_invoice, 'language_id')
            ?? $this->order->language_id
            ?? resolve_static(Language::class, 'default')?->getKey();
        $this->order->contact_id = data_get($this->order->address_invoice, 'contact_id');
        $this->order->tenant_id = $address->getTenantId();
    }

    public function updatedOrderIsConfirmed(): void
    {
        $this->skipRender();

        try {
            UpdateLockedOrder::make([
                'id' => $this->order->id,
                'is_confirmed' => $this->order->is_confirmed,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this, form: $this->order);
        }

        $this->toast()
            ->success(__(':model saved', ['model' => __('Order')]))
            ->send();
    }

    public function updatedReplicateOrderOrderTypeId(): void
    {
        $this->skipRender();

        $this->replicateOrder->address_delivery_id = resolve_static(OrderType::class, 'query')
            ->whereKey($this->replicateOrder->order_type_id)
            ->value('order_type_enum')
            ?->isPurchase()
                ? null
                : $this->replicateOrder->address_delivery_id ?? resolve_static(Contact::class, 'query')
                    ->whereKey($this->replicateOrder->contact_id)
                    ->value('delivery_address_id');
    }

    public function updatedScheduleParametersOrderTypeId(): void
    {
        $this->skipRender();

        $this->schedule->parameters['printLayouts'] = [];
        $layouts = json_encode($this->getPrintLayoutOptions());

        $this->js(<<<JS
            \$tallstackuiSelect('schedule-print-layouts').setOptions(JSON.parse('{$layouts}'))
        JS);
    }

    protected function fetchOrder(int $id): void
    {
        $order = resolve_static(OrderModel::class, 'query')
            ->whereKey($id)
            ->with([
                'addresses',
                'tenant:id,name',
                'contact.media' => fn (MorphMany $query) => $query->where('collection_name', 'avatar'),
                'contact.contactBankConnections:id,contact_id,iban,account_number',
                'currency:id,iso,name,symbol',
                'discounts' => fn (MorphMany $query) => $query->ordered()
                    ->select([
                        'id',
                        'name',
                        'model_type',
                        'model_id',
                        'discount',
                        'discount_percentage',
                        'discount_flat',
                        'order_column',
                        'is_percentage',
                    ]),
                'orderType:id,name,email_template_id,print_layouts,order_type_enum',
                'priceList:id,name,is_net',
                'users:id,name',
            ])
            ->firstOrFail();

        $this->order->fill($order);

        $this->printLayouts = $this->mapPrintLayouts();

        $invoice = $order->invoice();
        if ($invoice) {
            $this->order->invoice = [
                'url' => $invoice->getUrl(),
                'mime_type' => $invoice->mime_type,
                'name' => $invoice->name,
            ];
        }

        $this->hasFinalInvoice = (bool) $order->getFirstMedia('final-invoice');

        $activePaymentRun = $order->paymentRuns()
            ->select([
                'payment_runs.id',
                'payment_runs.state',
                'payment_runs.payment_run_type_enum',
                'payment_runs.created_at',
            ])
            ->whereNotIn('state', [NotSuccessful::$name, Discarded::$name])
            ->latest()
            ->first();

        $this->activePaymentRun = $activePaymentRun ? [
            'id' => $activePaymentRun->getKey(),
            'state' => $activePaymentRun->state->getValue(),
            'payment_run_type_enum' => $activePaymentRun->payment_run_type_enum?->value,
            'created_at' => $activePaymentRun->created_at?->locale(app()->getLocale())->isoFormat('L'),
        ] : null;
    }

    protected function getAvailableStates(array|string $fieldNames): void
    {
        $fieldNames = (array) $fieldNames;
        $model = app(OrderModel::class);

        foreach ($fieldNames as $fieldName) {
            $model->{$fieldName} = $this->order->{$fieldName};
            $states = app(OrderModel::class)->getStatesFor($fieldName)
                ->map(function ($item) {
                    return [
                        'label' => __($item),
                        'name' => $item,
                    ];
                });

            $this->availableStates[$fieldName] = $states
                ->whereIn(
                    'name',
                    array_merge(
                        [$model->{$fieldName}],
                        $model->{$fieldName}->transitionableStates()
                    )
                )
                ->toArray();
        }
    }

    protected function getBladeParameters(OffersPrinting $item): array|SerializableClosure|null
    {
        return new SerializableClosure(
            fn () => [
                'order' => resolve_static(OrderModel::class, 'query')
                    ->whereKey($item->getKey())
                    ->first(),
            ]
        );
    }

    protected function getDefaultTemplateId(OffersPrinting $item): ?int
    {
        return $item->orderType?->email_template_id;
    }

    protected function getPreferredLanguageId(OffersPrinting $item): ?int
    {
        return $item->language_id;
    }

    protected function getPrintLayouts(): array
    {
        return resolve_static(OrderModel::class, 'query')
            ->whereKey($this->order->id)
            ->with('orderType')
            ->first(['id', 'order_type_id'])
            ->resolvePrintViews();
    }

    protected function getSubject(OffersPrinting $item): string
    {
        return __(Str::headline($item->orderType->name)) . ' ' . $item->order_number;
    }

    protected function getTo(OffersPrinting $item, array $documents): array
    {
        $printViews = $item->resolvePrintViews();

        $invoiceDocs = array_filter(
            $documents,
            function (string $doc) use ($printViews) {
                try {
                    return resolve_static(data_get($printViews, $doc), 'isInvoice');
                } catch (Throwable) {
                    return false;
                }
            }
        );

        $address = $invoiceDocs
            ? $item->resolveMailableInvoiceAddress()
            : $item->contact?->mainAddress;

        $to = $address?->mail_addresses ?? [];

        if (array_diff($documents, $invoiceDocs)) {
            $to[] = $item->contact?->mainAddress?->email_primary;
        }

        return array_values(array_unique(array_filter($to)));
    }

    protected function supportsDocumentPreview(): bool
    {
        return true;
    }
}
