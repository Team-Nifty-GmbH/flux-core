<?php

namespace FluxErp\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Exception;
use FluxErp\Actions\Order\UpdateOrder;
use FluxErp\Actions\OrderPosition\PriceCalculation;
use FluxErp\Actions\OrderTransaction\CreateOrderTransaction;
use FluxErp\Actions\Transaction\CreateTransaction;
use FluxErp\Casts\Money;
use FluxErp\Casts\Percentage;
use FluxErp\Contracts\Calendarable;
use FluxErp\Contracts\IsSubscribable;
use FluxErp\Contracts\OffersPrinting;
use FluxErp\Contracts\Targetable;
use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Enums\PaymentRunTypeEnum;
use FluxErp\Events\Order\DocumentSignedEvent;
use FluxErp\Events\Order\OrderApprovalRequestEvent;
use FluxErp\Models\Pivots\AddressAddressTypeOrder;
use FluxErp\Models\Pivots\OrderPaymentRun;
use FluxErp\Models\Pivots\OrderProject;
use FluxErp\Models\Pivots\OrderSchedule;
use FluxErp\Models\Pivots\OrderTransaction;
use FluxErp\Models\Pivots\OrderUser;
use FluxErp\Models\Scopes\UserTenantScope;
use FluxErp\Rules\Numeric;
use FluxErp\Settings\SubscriptionSettings;
use FluxErp\States\Order\DeliveryState\DeliveryState;
use FluxErp\States\Order\OrderState;
use FluxErp\States\Order\PaymentState\InOpenPaymentRun;
use FluxErp\States\Order\PaymentState\InPayment;
use FluxErp\States\Order\PaymentState\Open;
use FluxErp\States\Order\PaymentState\Overpaid;
use FluxErp\States\Order\PaymentState\Paid;
use FluxErp\States\Order\PaymentState\PartialPaid;
use FluxErp\States\Order\PaymentState\PaymentState;
use FluxErp\States\PaymentRun\NotSuccessful;
use FluxErp\Support\Banking\Sepa;
use FluxErp\Support\Calculation\Rounding;
use FluxErp\Support\Collection\OrderCollection;
use FluxErp\Traits\HasStates;
use FluxErp\Traits\Model\CascadeSoftDeletes;
use FluxErp\Traits\Model\Commentable;
use FluxErp\Traits\Model\Communicatable;
use FluxErp\Traits\Model\Filterable;
use FluxErp\Traits\Model\HasFrontendAttributes;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasParentChildRelations;
use FluxErp\Traits\Model\HasSerialNumberRange;
use FluxErp\Traits\Model\HasTenantAssignment;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\Mentionable;
use FluxErp\Traits\Model\NormalizesBankAccount;
use FluxErp\Traits\Model\Printable;
use FluxErp\Traits\Model\Trackable;
use FluxErp\Traits\Scout\Searchable;
use FluxErp\View\Printing\Order\CancellationConfirmation;
use FluxErp\View\Printing\Order\DeliveryNote;
use FluxErp\View\Printing\Order\FinalInvoice;
use FluxErp\View\Printing\Order\Invoice;
use FluxErp\View\Printing\Order\Offer;
use FluxErp\View\Printing\Order\OrderConfirmation;
use FluxErp\View\Printing\Order\ProformaInvoice;
use FluxErp\View\Printing\Order\Refund;
use FluxErp\View\Printing\Order\Retoure;
use FluxErp\View\Printing\Order\SupplierOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Number;
use Illuminate\Support\Traits\Conditionable;
use Illuminate\Validation\ValidationException;
use RoundingMode;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Exceptions\UnauthorizedException;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class Order extends FluxModel implements Calendarable, HasMedia, InteractsWithDataTables, IsSubscribable, OffersPrinting, Targetable
{
    use CascadeSoftDeletes, Commentable, Communicatable, Conditionable, Filterable, HasFrontendAttributes,
        HasPackageFactory, HasParentChildRelations, HasSerialNumberRange, HasStates, HasTenantAssignment,
        HasUserModification, HasUuid, InteractsWithMedia, LogsActivity, Mentionable, NormalizesBankAccount, Printable;
    use Searchable {
        Searchable::scoutIndexSettings as baseScoutIndexSettings;
    }
    use Trackable {
        Printable::resolvePrintViews as protected printableResolvePrintViews;
        HasSerialNumberRange::getSerialNumber as protected hasSerialNumberRangeGetSerialNumber;
    }

    public static string $iconName = 'shopping-bag';

    protected array $cascadeDeletes = [
        'orderPositions',
        'schedules',
    ];

    protected ?string $detailRouteName = 'orders.id';

    protected $with = [
        'currency',
    ];

    protected static function booted(): void
    {
        static::saving(function (Order $order): void {
            if ($order->isDirty('address_invoice_id') && $order->address_invoice_id) {
                $addressInvoice = $order->addressInvoice()->with('country')->first();

                if (! $order->exists || ! $order->address_invoice) {
                    $order->address_invoice = $addressInvoice;
                }

                // Get additional attributes from address if not explicitly changed
                $order->language_id = (! $addressInvoice->language_id || $order->isDirty('language_id'))
                    ? $order->language_id
                    : $addressInvoice->language_id;
                $order->contact_id = $order->isDirty('contact_id')
                    ? $order->contact_id
                    : $addressInvoice->contact_id;

                $contact = $order->contact()->first();
                $order->price_list_id = ! $contact->price_list_id || $order->isDirty('price_list_id')
                    ? $order->price_list_id
                    : $contact->price_list_id;
                $order->payment_type_id = $order->isDirty('payment_type_id')
                    ? $order->payment_type_id
                    : ($contact->getPaymentTypeId(
                        (bool) $order->orderType()->value('order_type_enum')?->isPurchase()
                    ) ?? $order->payment_type_id);
                $order->tenant_id = ! $contact->tenant_id || $order->isDirty('tenant_id')
                    ? $order->tenant_id
                    : $contact->tenant_id;
            }

            if ($order->isDirty('address_delivery_id')
                && $order->address_delivery_id
                && ! $order->address_delivery
            ) {
                $order->address_delivery = $order->addressDelivery()->with('country')->first();
            }

            // reset to original
            if ($order->wasChanged(['order_number', 'invoice_number'])) {
                $order->order_number = $order->getOriginal('order_number');
                $order->invoice_number = $order->getOriginal('invoice_number');
            }

            if (! $order->exists && ! $order->order_number) {
                $order->getSerialNumber('order_number');
            }

            if ($order->isDirty('invoice_date') || $order->isDirty('payment_target')) {
                $order->payment_target_date = ($order->invoice_date && ! is_null($order->payment_target))
                    ? $order->invoice_date->copy()->addDays($order->payment_target)
                    : null;
            }

            if ($order->isDirty('invoice_date') || $order->isDirty('payment_discount_target')) {
                $order->payment_discount_target_date =
                    ($order->invoice_date && ! is_null($order->payment_discount_target))
                    ? $order->invoice_date->copy()->addDays($order->payment_discount_target)
                    : null;
            }

            if ($order->isDirty('invoice_number') && ! is_null($order->invoice_number)) {
                $orderPositions = $order->orderPositions()
                    ->whereNotNull('credit_account_id')
                    ->where('post_on_credit_account', '!=', 0)
                    ->get(['id', 'credit_account_id', 'credit_amount', 'post_on_credit_account']);

                DB::transaction(function () use ($order, $orderPositions): void {
                    foreach ($orderPositions as $orderPosition) {
                        $multiplier = match (true) {
                            $orderPosition->post_on_credit_account->value > 0 => 1,
                            $orderPosition->post_on_credit_account->value < 0 => -1,
                            default => 0,
                        };

                        if ($multiplier === 0) {
                            continue;
                        }

                        $transaction = CreateTransaction::make([
                            'contact_bank_connection_id' => $orderPosition->credit_account_id,
                            'currency_id' => $order->currency_id,
                            'value_date' => $order->order_date,
                            'booking_date' => $order->invoice_date,
                            'amount' => bcmul($orderPosition->credit_amount, $multiplier),
                            'purpose' => $orderPosition->getLabel(),
                        ])
                            ->validate()
                            ->execute();

                        if ($multiplier === -1) {
                            CreateOrderTransaction::make([
                                'transaction_id' => $transaction->id,
                                'order_id' => $order->id,
                                'amount' => $orderPosition->credit_amount,
                                'is_accepted' => true,
                            ])
                                ->validate()
                                ->execute();
                        }
                    }
                });

                $order->calculateBalance();

                if (is_null($order->payment_reminder_next_date) && ! is_null($order->payment_target_date)) {
                    $order->payment_reminder_next_date = $order->payment_target_date->copy()->addDays(
                        $order->payment_reminder_days_1
                    );
                }
            }

            if ($order->isDirty('contract_total_amount')) {
                $order->calculateBalance();
            }

            if ($order->isDirty(['payment_discount_percent', 'balance'])) {
                $order->calculateBalanceDueDiscount();
            }

            if ($order->isDirty('contact_bank_connection_id')) {
                $order->unsetRelation('contactBankConnection');
            }

            if (
                (
                    $order->isDirty('iban')
                    && $order->iban
                    && str_replace(' ', '', strtoupper($order->iban)) !== $order->contactBankConnection?->iban
                )
                || (
                    $order->isDirty('account_number')
                    && $order->account_number
                    && $order->account_number !== $order->contactBankConnection?->account_number
                )
            ) {
                $order->contact_bank_connection_id = null;
            }

            if (
                $order->isDirty('contact_bank_connection_id')
                && ! $order->isDirty(['iban', 'account_number'])
                && $connection = $order->contactBankConnection
            ) {
                $order->iban = $connection->iban;
                $order->account_number = $connection->account_number;
                $order->bank_code = $connection->bank_code;
                $order->bank_country_id = $connection->bank_country_id;
                $order->account_holder = $connection->account_holder;
                $order->bank_name = $connection->bank_name;
                $order->bic = $connection->bic;
            }

            if ($order->isDirty('iban') && $order->iban) {
                $order->iban = str_replace(' ', '', strtoupper($order->iban));
            }
        });

        static::saved(function (Order $order): void {
            if ($order->wasChanged('is_locked')) {
                $order->broadcastEvent('locked');
            }

            if (
                (
                    $order->wasChanged('approval_user_id')
                    || $order->wasRecentlyCreated
                )
                && $order->approval_user_id
            ) {
                $order->approvalUser?->subscribeNotificationChannel($order->broadcastChannel());

                event(OrderApprovalRequestEvent::make($order));
            }

            if (
                ($order->wasChanged('responsible_user_id') || $order->wasRecentlyCreated)
                && $order->responsible_user_id
            ) {
                $order->responsibleUser?->subscribeNotificationChannel($order->broadcastChannel());
            }

            // The responsible user holds a wildcard subscription already, creator and agent only
            // need to hear about signatures, which arrive on the public link without anyone logged in.
            // On insert the original attributes are not synced yet, created_by is the authenticated user.
            $signedEvent = resolve_static(DocumentSignedEvent::class, 'class');
            if ($order->wasChanged('agent_id') && $order->getOriginal('agent_id')) {
                $formerAgent = resolve_static(User::class, 'query')
                    ->whereKey($order->getOriginal('agent_id'))
                    ->first();

                if ($formerAgent && ! $order->getCreatedBy()?->is($formerAgent)) {
                    $formerAgent->unsubscribeNotificationChannel($order->broadcastChannel(), $signedEvent);
                }
            }

            collect([
                $order->wasRecentlyCreated ? auth()->user() : null,
                ($order->wasRecentlyCreated || $order->wasChanged('agent_id')) && $order->agent_id
                    ? $order->agent()->first()
                    : null,
            ])
                ->filter(fn ($user) => $user instanceof User)
                ->unique(fn (User $user) => $user->getKey())
                ->each(function (User $user) use ($order, $signedEvent): void {
                    try {
                        $user->subscribeNotificationChannel($order->broadcastChannel(), $signedEvent);
                    } catch (UnauthorizedException|ValidationException) {
                    }
                });

            // Every write to a generated order routes through here, so the parent
            // contract's remaining balance stays current no matter which action
            // created or adjusted the child.
            if (
                ($order->wasRecentlyCreated || $order->wasChanged('total_gross_price'))
                && $order->created_from_id
            ) {
                $contract = $order->createdFrom;

                if (
                    ! is_null($contract?->contract_total_amount)
                    && $contract->orderType?->order_type_enum?->isSubscription()
                ) {
                    $contract->calculateBalance()->save();
                }
            }
        });

        static::deleted(function (Order $order): void {
            $purchaseInvoice = $order->purchaseInvoice;

            if ($purchaseInvoice) {
                $movedMedia = $order->getFirstMedia('invoice')
                    ?->move($purchaseInvoice, 'purchase_invoice');

                $update = ['order_id' => null];

                if ($movedMedia) {
                    $update['media_id'] = $movedMedia->getKey();
                }

                $purchaseInvoice->update($update);
            }
        });
    }

    // Public static methods
    public static function aggregateColumns(string $type): array
    {
        return match ($type) {
            'count' => ['id'],
            'sum', 'avg' => [
                'total_base_net_price',
                'total_base_gross_price',
                'total_base_discounted_net_price',
                'total_base_discounted_gross_price',
                'gross_profit',
                'total_purchase_price',
                'total_cost',
                'margin',
                'total_net_price',
                'total_gross_price',
                'balance',
            ],
            default => [],
        };
    }

    public static function aggregateTypes(): array
    {
        return [
            'avg',
            'count',
            'sum',
        ];
    }

    public static function fromCalendarEvent(array $event, string $action): UpdateOrder
    {
        return UpdateOrder::make([
            'id' => data_get($event, 'id'),
            'system_delivery_date' => data_get($event, 'start'),
            'system_delivery_date_end' => data_get($event, 'end'),
        ]);
    }

    public static function getGenericChannelEvents(): array
    {
        return array_merge(
            parent::getGenericChannelEvents(),
            [
                'locked',
            ]
        );
    }

    public static function ownerColumns(): array
    {
        return [
            'approval_user_id',
            'agent_id',
            'responsible_user_id',
            'created_by',
            'updated_by',
        ];
    }

    public static function scoutIndexSettings(): ?array
    {
        return static::baseScoutIndexSettings() ?? [
            'filterableAttributes' => [
                'parent_id',
                'contact_id',
                'is_locked',
            ],
        ];
    }

    public static function timeframeColumns(): array
    {
        return [
            'order_date',
            'invoice_date',
            'system_delivery_date',
            'system_delivery_date_end',
            'customer_delivery_date',
            'date_of_approval',
            'created_at',
            'updated_at',
        ];
    }

    public static function toCalendar(): array
    {
        $bluePrint = [
            'resourceEditable' => false,
            'hasRepeatableEvents' => false,
            'isPublic' => false,
            'isShared' => false,
            'permission' => 'owner',
            'group' => 'other',
            'isVirtual' => true,
            'color' => '#3b82f6',
        ];

        return [
            array_merge(
                $bluePrint,
                [
                    'id' => base64_encode(morph_alias(static::class)),
                    'modelType' => morph_alias(static::class),
                    'name' => __('Orders'),
                    'hasNoEvents' => true,
                    'children' => resolve_static(OrderType::class, 'query')
                        ->where('is_active', true)
                        ->get([
                            'id',
                            'name',
                        ])
                        ->map(fn (OrderType $orderType) => array_merge(
                            $bluePrint,
                            [
                                'id' => base64_encode(
                                    morph_alias(static::class) . ':' . $orderType->getKey()
                                ),
                                'modelType' => morph_alias(static::class),
                                'name' => $orderType->name,
                                'order_type_id' => $orderType->getKey(),
                            ]
                        ))
                        ->values()
                        ->toArray(),
                ]
            ),
        ];
    }

    public static function mentionTypeIcon(): string
    {
        return 'document-text';
    }

    // Number and commission first, then the texts written on the order. The invoice address is left out: Meilisearch
    // fails the whole batch on a key missing from a json column, and the snapshot does not always carry every key.
    protected static function embedderDocumentTemplate(): ?string
    {
        return implode("\n", [
            '{{ doc.order_number }} {{ doc.invoice_number }} {{ doc.commission }}',
            '{{ doc.header | strip_html }}',
            '{{ doc.footer | strip_html }}',
            '{{ doc.logistic_note }}',
        ]);
    }

    protected function casts(): array
    {
        return [
            'address_invoice' => 'array',
            'address_delivery' => 'array',
            'state' => OrderState::class,
            'payment_state' => PaymentState::class,
            'delivery_state' => DeliveryState::class,
            'total_base_net_price' => Money::class,
            'total_base_gross_price' => Money::class,
            'total_base_discounted_net_price' => Money::class,
            'total_base_discounted_gross_price' => Money::class,
            'gross_profit' => Money::class,
            'total_purchase_price' => Money::class,
            'total_cost' => Money::class,
            'margin' => Money::class,
            'subtotal_net_price' => Money::class,
            'subtotal_gross_price' => Money::class,
            'subtotal_vats' => 'array',
            'total_net_price' => Money::class,
            'total_gross_price' => Money::class,
            'total_vats' => 'array',
            'total_discount_percentage' => Percentage::class,
            'total_discount_flat' => Money::class,
            'total_position_discount_percentage' => Percentage::class,
            'total_position_discount_flat' => Money::class,
            'balance' => Money::class,
            'contract_total_amount' => Money::class,
            'payment_reminder_next_date' => 'date',
            'order_date' => 'date',
            'invoice_date' => 'date',
            'payment_target_date' => 'date',
            'payment_discount_target_date' => 'date',
            'system_delivery_date' => 'date',
            'system_delivery_date_end' => 'date',
            'customer_delivery_date' => 'date',
            'date_of_approval' => 'date',
            'is_locked' => 'boolean',
            'is_self_billed' => 'boolean',
            'is_imported' => 'boolean',
            'is_confirmed' => 'boolean',
            'requires_approval' => 'boolean',
        ];
    }

    // Relations
    public function addressDelivery(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'address_delivery_id');
    }

    public function addresses(): BelongsToMany
    {
        return $this->belongsToMany(Address::class, 'address_address_type_order')
            ->using(AddressAddressTypeOrder::class)
            ->withPivot(['address_type_id', 'address']);
    }

    public function addressInvoice(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'address_invoice_id');
    }

    public function addressTypes(): BelongsToMany
    {
        return $this->belongstoMany(AddressType::class, 'address_address_type_order')
            ->using(AddressAddressTypeOrder::class)
            ->withPivot('address_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function approvalUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approval_user_id');
    }

    public function bankCountry(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'bank_country_id');
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function contactBankConnection(): BelongsTo
    {
        return $this->belongsTo(ContactBankConnection::class);
    }

    public function createdFrom(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'created_from_id');
    }

    public function createdOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'created_from_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function discounts(): MorphMany
    {
        return $this->morphMany(Discount::class, 'model');
    }

    public function language(): BelongsTo
    {
        return $this->belongsTo(Language::class);
    }

    public function ledgerBookings(): MorphMany
    {
        // The balance is made of all of them, whoever looks at the order
        return $this->morphMany(LedgerBooking::class, 'source')
            ->withoutGlobalScope(UserTenantScope::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function orderPositions(): HasMany
    {
        return $this->hasMany(OrderPosition::class);
    }

    public function orderTransactions(): HasMany
    {
        return $this->hasMany(OrderTransaction::class);
    }

    public function orderType(): BelongsTo
    {
        return $this->belongsTo(OrderType::class);
    }

    public function paymentReminders(): HasMany
    {
        return $this->hasMany(PaymentReminder::class);
    }

    public function paymentRuns(): BelongsToMany
    {
        return $this->belongsToMany(PaymentRun::class, 'order_payment_run')
            ->using(OrderPaymentRun::class);
    }

    public function paymentType(): BelongsTo
    {
        return $this->belongsTo(PaymentType::class);
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function purchaseInvoice(): HasOne
    {
        return $this->hasOne(PurchaseInvoice::class);
    }

    public function rebateAgreement(): HasOne
    {
        return $this->hasOne(RebateAgreement::class, 'rebate_order_id');
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function schedules(): BelongsToMany
    {
        return $this->belongsToMany(Schedule::class, 'order_schedule')
            ->using(OrderSchedule::class);
    }

    public function supplementedProjects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'order_project')
            ->using(OrderProject::class);
    }

    public function tasks(): HasManyThrough
    {
        return $this->hasManyThrough(Task::class, Project::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function transactions(): BelongsToMany
    {
        return $this->belongsToMany(Transaction::class, 'order_transaction')
            ->using(OrderTransaction::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'order_user')
            ->using(OrderUser::class);
    }

    public function vatRate(): BelongsTo
    {
        return $this->belongsTo(VatRate::class);
    }

    public function vatRates(): HasManyThrough
    {
        return $this->hasManyThrough(
            VatRate::class,
            OrderPosition::class,
            'order_id',
            'id',
            'id',
            'vat_rate_id'
        );
    }

    // Media
    public function finalInvoice(): ?Media
    {
        return $this->getFirstMedia('final-invoice');
    }

    public function invoice(): ?Media
    {
        return $this->getFirstMedia('invoice')
            ?? $this->getFirstMedia('final-invoice')
            ?? $this->getFirstMedia('refund')
            ?? ($this->createdFrom?->orderType?->order_type_enum?->isSubscription()
                ? $this->createdFrom->getFirstMedia('invoice')
                : null);
    }

    public function refund(): ?Media
    {
        return $this->getFirstMedia('refund');
    }

    // Public methods
    public function broadcastOn(string $event): array
    {
        return array_merge(
            Arr::wrap(parent::broadcastOn($event)),
            $this->recordBroadcastChannels(Contact::class, [
                $this->contact_id,
                data_get($this->getPrevious(), 'contact_id'),
            ]),
            $this->recordBroadcastChannels(User::class, [
                $this->approval_user_id,
                data_get($this->getPrevious(), 'approval_user_id'),
            ])
        );
    }

    public function calculateBalance(): static
    {
        // Subscription contracts are never invoiced themselves; their balance tracks
        // the remaining contract volume instead of an open invoice amount. Generated
        // rates store their totals signed inconsistently (replication applies the
        // type multiplier, AdjustOrderTotal counteracts it), so sum absolutes.
        if ($this->orderType?->order_type_enum?->isSubscription()) {
            $this->balance = is_null($this->contract_total_amount)
                ? null
                : bcround(
                    bcsub(
                        $this->contract_total_amount,
                        (string) $this->createdOrders()
                            ->selectRaw('COALESCE(SUM(ABS(total_gross_price)), 0) AS aggregate')
                            ->value('aggregate'),
                        9
                    ),
                    2
                );

            return $this;
        }

        $this->balance = bcround(
            bcsub(
                $this->total_gross_price,
                $this->totalPaid(),
                9
            ),
            2
        );

        return $this;
    }

    public function calculateBalanceDueDiscount(): static
    {
        if (! is_null($this->balance)
            && ! is_null($this->payment_discount_percent)
            && bccomp($this->payment_discount_percent, 0) > 0
        ) {
            $discountAmount = bcmul($this->balance, $this->payment_discount_percent);
            $this->balance_due_discount = bcsub($this->balance, $discountAmount);
        } else {
            $this->balance_due_discount = null;
        }

        return $this;
    }

    public function calculateDiscounts(): static
    {
        $multiplier = $this->orderType?->order_type_enum?->multiplier() ?? 1;

        $this->total_net_price = bcround(
            $this->discounts()
                ->ordered()
                ->get(['id', 'discount', 'is_percentage'])
                ->reduce(
                    function (string|float|int $previous, Discount $discount) use ($multiplier): string|float|int {
                        $new = $discount->is_percentage
                            ? discount($previous, $discount->discount)
                            : bcsub($previous, $this->signedFlatDiscount($discount, $multiplier), 9);

                        $new = bccomp($multiplier, 1) === 0 ? max(0, $new) : min(0, $new);

                        $discount->update([
                            'discount_percentage' => diff_percentage($previous, $new),
                            'discount_flat' => bcround(
                                bcsub($previous, $new, 9),
                                2,
                                RoundingMode::HalfTowardsZero
                            ),
                        ]);

                        return $new;
                    },
                    $this->total_net_price ?? 0
                ),
            2
        );

        $this->total_discount_percentage = diff_percentage($this->total_base_net_price, $this->total_net_price);
        $this->total_discount_flat = bcsub($this->total_base_net_price, $this->total_net_price, 9);

        return $this;
    }

    public function calculateMargin(): static
    {
        $this->margin = Rounding::round(
            discount(
                $this->orderPositions()
                    ->where('is_alternative', false)
                    ->sum('margin'),
                $this->discountPercentage
            )
        );

        $variableCosts = 0;
        $variableCosts = bcadd($variableCosts, $this->commissions()->sum('commission'));
        $variableCosts = bcadd($variableCosts, $this->workTimes()->where('is_locked', true)->sum('total_cost'));
        $variableCosts = bcadd($variableCosts, $this->projects()->sum('total_cost'));
        $this->total_cost = $variableCosts;

        $this->gross_profit = Rounding::round(
            bcsub($this->margin, $this->total_cost, 9),
            2
        );

        return $this;
    }

    public function calculatePaymentState(): static
    {
        $paymentState = Open::class;

        if ($this->transactions()->exists() || $this->ledgerBookings()->exists()) {
            $totalPaid = bcround($this->totalPaid(), 2);
            $totalGrossPrice = bcround($this->total_gross_price, 2);

            $paymentState = match (true) {
                bccomp($totalPaid, $totalGrossPrice, 2) === 0 => Paid::class,
                // e.g. a payment and its charge back cancel each other out
                bccomp($totalPaid, 0, 2) === 0 => Open::class,
                bccomp($totalPaid, 0, 2) === bccomp($totalGrossPrice, 0, 2)
                    && bccomp(bcabs($totalPaid), bcabs($totalGrossPrice), 2) === 1 => Overpaid::class,
                default => PartialPaid::class,
            };
        }

        // Don't reset to Open if order is in a payment run state
        // Payment run lifecycle manages InOpenPaymentRun and InPayment
        // A partial payment made before entering the run keeps the run state,
        // any payment after that is shown as partial payment
        $inPaymentRun = $this->payment_state instanceof InOpenPaymentRun
            || $this->payment_state instanceof InPayment;
        $keepPaymentRunState = $inPaymentRun
            && match ($paymentState) {
                Open::class => true,
                PartialPaid::class => bccomp(
                    bcround(
                        $this->paymentRuns()
                            ->orderByDesc('order_payment_run.pivot_id')
                            ->value('order_payment_run.total_paid_at_entry') ?? 0,
                        2
                    ),
                    $totalPaid,
                    2
                ) === 0,
                default => false,
            };

        if (! $keepPaymentRunState && $this->payment_state->canTransitionTo($paymentState)) {
            $this->payment_state->transitionTo($paymentState);
        }

        // Once booked, a payment run no longer holds the order, even if the payment is returned later
        if (in_array($paymentState, [Paid::class, Overpaid::class]) && $this->getKey()) {
            resolve_static(OrderPaymentRun::class, 'query')
                ->where('order_id', $this->getKey())
                ->where('is_settled', false)
                ->update(['is_settled' => true]);
        }

        $this->calculateBalance();

        return $this;
    }

    public function calculatePrices(): static
    {
        return $this
            ->calculateShippingVat()
            ->calculateTotalNetPrice()
            ->calculateDiscounts()
            ->calculateTotalVats()
            ->calculateTotalGrossPrice()
            ->calculateTotalsFromGrossPositions()
            ->calculateMargin()
            ->when(! is_null($this->invoice_number), fn (Order $order) => $order->calculatePaymentState());
    }

    /**
     * Shipping is an ancillary service and shares the vat rate of the goods it ships
     * (Art. 78 VAT Directive, Abschn. 3.10 UStAE). Goods with mixed rates give the
     * shipping a rate weighted by their net value and no vat_rate_id, so the vat totals
     * split it over the rates of the goods. Without goods the shipping keeps the rate
     * of its own product.
     */
    public function calculateShippingVat(): static
    {
        if ($this->invoice_number) {
            return $this;
        }

        [$shippingPositions, $goods] = $this->orderPositions()
            ->where('is_alternative', false)
            ->where(fn (Builder $query) => $query
                ->where('is_free_text', false)
                ->orWhereDoesntHave('children')
            )
            ->whereNotNull('vat_rate_percentage')
            ->with([
                'product:id,parent_id,vat_rate_id,is_shipping_item',
                'product.vatRate:id,rate_percentage',
            ])
            ->get()
            ->partition(fn (OrderPosition $orderPosition): bool => (bool) $orderPosition->product?->is_shipping_item);

        if ($shippingPositions->isEmpty()) {
            return $this;
        }

        $netByVatRate = $goods
            ->groupBy(
                fn (OrderPosition $orderPosition): string => (string) (
                    $orderPosition->vat_rate_id ?? $orderPosition->vat_rate_percentage
                )
            )
            ->map(fn (Collection $positions): array => [
                'net' => $positions->reduce(
                    fn (string $carry, OrderPosition $orderPosition): string => bcadd(
                        $carry,
                        $orderPosition->total_net_price,
                        9
                    ),
                    '0'
                ),
                'vat_rate_id' => $positions->first()->vat_rate_id,
                'vat_rate_percentage' => $positions->first()->vat_rate_percentage,
            ]);
        $goodsNet = $netByVatRate
            ->reduce(fn (string $carry, array $rate): string => bcadd($carry, $rate['net'], 9), '0');
        $sharedVatRatePercentage = bccomp($goodsNet, 0, 9) === 0
            ? null
            : $netByVatRate->reduce(
                fn (string $carry, array $rate): string => bcadd(
                    $carry,
                    bcmul(bcdiv($rate['net'], $goodsNet, 9), $rate['vat_rate_percentage'], 9),
                    9
                ),
                '0'
            );

        foreach ($shippingPositions as $shippingPosition) {
            if (is_null($sharedVatRatePercentage)) {
                $vatRateId = $shippingPosition->product?->vat_rate_id;
                $vatRatePercentage = $shippingPosition->product?->vatRate?->rate_percentage;

                if (is_null($vatRatePercentage)) {
                    continue;
                }
            } else {
                $vatRateId = $netByVatRate->count() === 1 ? $netByVatRate->first()['vat_rate_id'] : null;
                $vatRatePercentage = $sharedVatRatePercentage;
            }

            if (
                $shippingPosition->vat_rate_id === $vatRateId
                && bccomp($shippingPosition->vat_rate_percentage, $vatRatePercentage, 9) === 0
            ) {
                continue;
            }

            $shippingPosition->vat_rate_id = $vatRateId;
            PriceCalculation::make($shippingPosition, ['vat_rate_percentage' => $vatRatePercentage])
                ->calculate();
            unset($shippingPosition->unit_price);
            $shippingPosition->save();
        }

        return $this;
    }

    public function calculateSubscriptionEndDate(): Carbon|CarbonInterface
    {
        $schedule = $this->schedules()->first();

        if (! $schedule) {
            return now();
        }

        $settings = app(SubscriptionSettings::class);
        $parameters = $schedule->parameters ?? [];

        $noticeValue = $parameters['cancellationNoticeValue'] ?? $settings->default_cancellation_notice_value;
        $noticeUnit = $parameters['cancellationNoticeUnit'] ?? $settings->default_cancellation_notice_unit;

        $minDurationValue = $parameters['minimumDurationValue'] ?? $settings->default_minimum_duration_value;
        $minDurationUnit = $parameters['minimumDurationUnit'] ?? $settings->default_minimum_duration_unit;

        $now = now();
        $nextRenewal = $schedule->due_at ?? $now;
        $cancellationDeadline = $nextRenewal->copy()->sub($noticeUnit, $noticeValue);

        $endFromNotice = $now->gt($cancellationDeadline)
            ? ($schedule->ends_at ?? $nextRenewal)
            : $nextRenewal;

        if ($minDurationValue > 0) {
            $endFromMinDuration = Carbon::parse($this->order_date)
                ->add($minDurationUnit, $minDurationValue);

            return $endFromNotice->gt($endFromMinDuration) ? $endFromNotice : $endFromMinDuration;
        }

        return $endFromNotice;
    }

    public function calculateTotalGrossPrice(): static
    {
        $totalVat = array_reduce(
            $this->total_vats ?? [],
            fn (string $carry, array $item): string => bcadd($carry, data_get($item, 'total_vat_price', 0)),
            0
        );

        $this->total_gross_price = bcround(
            bcadd($this->total_net_price, $totalVat),
            2
        );

        $totalBaseGross = $this->orderPositions()
            ->where('is_alternative', false)
            ->sum('total_base_gross_price');

        $this->total_base_gross_price = bcround($totalBaseGross, 2);
        $this->total_base_discounted_gross_price = $this->total_gross_price;

        return $this;
    }

    public function calculateTotalNetPrice(): static
    {
        $totalNet = $this->orderPositions()
            ->where('is_alternative', false)
            ->where(fn ($q) => $q->where('is_free_text', false)->orWhereDoesntHave('children'))
            ->sum('total_net_price');
        $totalBaseNet = $this->orderPositions()
            ->where('is_alternative', false)
            ->where(fn ($q) => $q->where('is_free_text', false)->orWhereDoesntHave('children'))
            ->sum('total_base_net_price');

        $this->total_net_price = bcround($totalNet, 2);
        $this->total_base_net_price = bcround($totalBaseNet, 2);
        $this->total_base_discounted_net_price = $this->total_net_price;

        $this->total_position_discount_percentage = diff_percentage(
            $this->total_base_net_price,
            $this->total_net_price
        );
        $this->total_position_discount_flat = bcsub(
            $this->total_base_net_price,
            $this->total_net_price,
            9
        );

        return $this;
    }

    public function calculateTotalsFromGrossPositions(): static
    {
        if ($this->discounts()->exists()) {
            return $this;
        }

        $positions = $this->orderPositions()
            ->where('is_alternative', false)
            ->where('is_free_text', false)
            ->get([
                'id',
                'vat_rate_id',
                'total_base_gross_price',
                'total_gross_price',
                'vat_rate_percentage',
                'is_net',
            ]);

        if (
            $positions->isEmpty()
            || $positions->contains(fn (OrderPosition $orderPosition): bool => $orderPosition->is_net
                || is_null($orderPosition->vat_rate_id)
                || is_null($orderPosition->vat_rate_percentage)
            )
        ) {
            return $this;
        }

        $split = function (Collection $ratePositions, float|int|string $rate, string $column): array {
            $gross = bcround(
                $ratePositions->reduce(
                    fn (string $carry, OrderPosition $item): string => bcadd(
                        $carry,
                        $item->{$column} ?? 0,
                        9
                    ),
                    '0'
                ),
                2
            );
            $vat = bcround(
                bcsub(
                    $gross,
                    bcdiv($gross, bcadd(1, $rate, 9), 9),
                    9
                ),
                2
            );

            return [$gross, $vat];
        };

        $byVatRate = $positions->groupBy('vat_rate_id')
            ->map(function (Collection $ratePositions) use ($split): array {
                $rate = $ratePositions->first()->vat_rate_percentage;

                [$gross, $vat] = $split($ratePositions, $rate, 'total_gross_price');
                [$baseGross, $baseVat] = $split($ratePositions, $rate, 'total_base_gross_price');

                return [
                    'vat_rate_percentage' => $rate,
                    'vat_rate_id' => $ratePositions->first()->vat_rate_id,
                    'gross' => $gross,
                    'total_vat_price' => $vat,
                    'total_net_price' => bcsub($gross, $vat, 2),
                    'base_net' => bcsub($baseGross, $baseVat, 2),
                ];
            });

        $sum = fn (string $key): string => $byVatRate->reduce(
            fn (string $carry, array $rate): string => bcadd($carry, $rate[$key], 2),
            '0'
        );

        $this->total_gross_price = $sum('gross');
        $this->total_net_price = $sum('total_net_price');
        $this->total_base_net_price = $sum('base_net');
        $this->total_base_discounted_gross_price = $this->total_gross_price;
        $this->total_base_discounted_net_price = $this->total_net_price;
        $this->total_position_discount_percentage = diff_percentage(
            $this->total_base_net_price,
            $this->total_net_price
        );
        $this->total_position_discount_flat = bcsub($this->total_base_net_price, $this->total_net_price, 9);
        $this->total_vats = $byVatRate
            ->map(fn (array $rate): array => [
                'vat_rate_percentage' => $rate['vat_rate_percentage'],
                'vat_rate_id' => $rate['vat_rate_id'],
                'total_vat_price' => $rate['total_vat_price'],
                'total_net_price' => $rate['total_net_price'],
                'total_discount' => '0.00',
            ])
            ->sortBy('vat_rate_percentage')
            ->values()
            ->toArray();

        return $this;
    }

    /**
     * Shipping with a weighted rate has no vat_rate_id and no rate of its own to report.
     * Its net amount is spread over the rates of the goods by their share of the goods net,
     * which is what the weighted rate was derived from.
     */
    public function calculateTotalVats(): static
    {
        $positionsByVatRate = $this->orderPositions()
            ->where('is_alternative', false)
            ->where(fn ($q) => $q->where('is_free_text', false)->orWhereDoesntHave('children'))
            ->whereNotNull('vat_rate_percentage')
            ->where(fn (Builder $query) => $query
                ->whereNotNull('vat_rate_id')
                ->orWhereDoesntHave('product', fn (Builder $query) => $query->where('is_shipping_item', true))
            )
            ->reorder()
            ->groupBy(['vat_rate_percentage', 'vat_rate_id'])
            ->selectRaw('sum(total_net_price) as total_net_price, vat_rate_percentage, vat_rate_id')
            ->get()
            ->keyBy(fn (OrderPosition $item) => $item->vat_rate_id ?? $item->vat_rate_percentage);

        $sharedShippingNet = (string) $this->orderPositions()
            ->where('is_alternative', false)
            ->whereNull('vat_rate_id')
            ->whereNotNull('vat_rate_percentage')
            ->whereRelation('product', 'is_shipping_item', true)
            ->sum('total_net_price');
        $goodsNet = $positionsByVatRate->reduce(
            fn (string $carry, OrderPosition $item) => bcadd($carry, $item->total_net_price, 9),
            '0'
        );

        $hasSharedShipping = bccomp($sharedShippingNet, 0, 9) !== 0 && bccomp($goodsNet, 0, 9) !== 0;

        if ($hasSharedShipping) {
            $positionsByVatRate->transform(
                function (OrderPosition $item) use ($sharedShippingNet, $goodsNet): OrderPosition {
                    $item->total_net_price = bcadd(
                        $item->total_net_price,
                        bcmul($sharedShippingNet, bcdiv($item->total_net_price, $goodsNet, 9), 9),
                        9
                    );

                    return $item;
                }
            );
        }

        $baseAmounts = $positionsByVatRate->mapWithKeys(
            fn (OrderPosition $item) => [($item->vat_rate_id ?? $item->vat_rate_percentage) => $item->total_net_price]
        );

        $multiplier = $this->orderType->order_type_enum->multiplier();
        foreach ($this->discounts()->ordered()->get() as $discount) {
            if ($discount->is_percentage) {
                $positionsByVatRate->transform(function (OrderPosition $item) use ($discount): OrderPosition {
                    $item->total_net_price = discount($item->total_net_price, $discount->discount);

                    return $item;
                });
            } else {
                $total = $positionsByVatRate->reduce(
                    fn (string $carry, OrderPosition $item) => bcadd($carry, $item->total_net_price, 9),
                    0
                );

                if (bccomp($multiplier, -1) === 0) {
                    $remainingTotal = min(0, bcsub($total, $this->signedFlatDiscount($discount, $multiplier), 9));
                } else {
                    $remainingTotal = max(0, bcsub($total, $discount->discount, 9));
                }

                $positionsByVatRate->transform(
                    function (OrderPosition $item) use ($total, $remainingTotal): OrderPosition {
                        $proportion = bcdiv($item->total_net_price, $total, 9);
                        $item->total_net_price = bcmul($remainingTotal, $proportion, 9);

                        return $item;
                    });
            }
        }

        $this->total_vats = $positionsByVatRate
            ->map(function (OrderPosition $item) use ($baseAmounts): array {
                return [
                    'vat_rate_percentage' => $item->vat_rate_percentage,
                    'vat_rate_id' => $item->vat_rate_id,
                    'total_vat_price' => bcround(
                        bcmul(
                            $item->total_net_price ?? 0,
                            $item->vat_rate_percentage,
                            9
                        ),
                        2
                    ),
                    'total_net_price' => bcround($item->total_net_price ?? 0, 2),
                    'total_discount' => bcround(
                        bcsub(
                            $baseAmounts->get($item->vat_rate_id ?? $item->vat_rate_percentage) ?? 0,
                            $item->total_net_price,
                            9
                        ),
                        2
                    ),
                ];
            })
            ->sortBy('vat_rate_percentage')
            ->values()
            ->toArray();

        if ($hasSharedShipping) {
            $this->balanceRoundedTotalVats($positionsByVatRate);
        }

        return $this;
    }

    public function costColumn(): ?string
    {
        return 'total_cost';
    }

    /**
     * @throws Exception
     */
    public function getAvatarUrl(): ?string
    {
        return $this->contact?->getAvatarUrl() ?: static::icon()->getUrl();
    }

    public function getDescription(): ?string
    {
        $currencyIso = $this->currency?->iso
            ?? resolve_static(Currency::class, 'default')?->iso
            ?? '';

        $parts = array_filter(
            [
                $this->invoice_number ?? $this->order_number,
                $this->commission,
                sprintf(
                    '%s (%s %s)',
                    Number::currency($this->total_gross_price, $currencyIso, app()->getLocale()),
                    Number::currency($this->total_net_price, $currencyIso, app()->getLocale()),
                    __('net'),
                ),
            ],
            fn (?string $part) => ! blank($part)
        );

        return implode(' - ', $parts);
    }

    public function getEmailTemplateModelType(): ?string
    {
        return morph_alias(static::class);
    }

    public function getLabel(): ?string
    {
        return $this->orderType?->name
            . ' - '
            . ($this->invoice_number ?? $this->order_number)
            . ' - '
            . data_get($this->address_invoice, 'name');
    }

    public function getPrintViews(): array
    {
        return [
            'invoice' => Invoice::class,
            'final-invoice' => FinalInvoice::class,
            'proforma-invoice' => ProformaInvoice::class,
            'offer' => Offer::class,
            'order-confirmation' => OrderConfirmation::class,
            'retoure' => Retoure::class,
            'refund' => Refund::class,
            'delivery-note' => DeliveryNote::class,
            'cancellation-confirmation' => CancellationConfirmation::class,
            'supplier-order' => SupplierOrder::class,
        ];
    }

    public function getSerialNumber(string|array $types, ?int $tenantId = null): static
    {
        if (in_array('invoice_number', Arr::wrap($types))) {
            if (! $this->contact()->exists()) {
                throw ValidationException::withMessages([
                    'contact_id' => [__('The contact of this order no longer exists')],
                ]);
            }

            $rules = [
                'has_contact_delivery_lock' => 'declined',
            ];
            $data = [
                'has_contact_delivery_lock' => $this->contact->has_delivery_lock,
            ];
            $messages = [
                'has_contact_delivery_lock.declined' => __('The contact has a delivery lock'),
            ];

            if (! is_null($creditLine = $this->contact->credit_line)) {
                $rules['balance'] = app(Numeric::class, ['max' => $creditLine]);
                $data['balance'] = bcadd($this->contact->orders()->unpaid()->sum('balance'), $this->total_gross_price);
                $messages['balance'][get_class($rules['balance'])] =
                    __('The credit line of the contact is exceeded');
            }

            Validator::make($data, $rules, $messages)->validate();
        }

        return $this->hasSerialNumberRangeGetSerialNumber($types, $tenantId);
    }

    public function getUrl(): ?string
    {
        return $this->detailRoute();
    }

    public function mappableDeliveryAddress(): array|object|null
    {
        if (data_get($this->address_delivery, 'latitude') && data_get($this->address_delivery, 'longitude')) {
            return $this->address_delivery;
        }

        if ($this->addressDelivery?->latitude && $this->addressDelivery?->longitude) {
            return $this->addressDelivery;
        }

        return $this->address_delivery ?? $this->addressDelivery;
    }

    public function newCollection(array $models = []): Collection
    {
        return app(OrderCollection::class, ['items' => $models]);
    }

    public function payeeBankDetails(): array
    {
        $source = $this->iban || $this->account_number ? $this : $this->contactBankConnection;

        return [
            'iban' => $source?->iban,
            'bic' => $source?->bic,
            'account_number' => $source?->account_number,
            'bank_code' => $source?->bank_code,
            'bank_country_iso' => $source?->bankCountry?->iso_alpha2,
            'account_holder' => $source?->account_holder,
            'bank_name' => $source?->bank_name,
        ];
    }

    public function recalculateOrderPositionSlugPositions(): static
    {
        DB::table('order_positions')
            ->where('order_id', $this->getKey())
            ->whereNull('parent_id')
            ->update([
                'slug_position' => DB::raw('LPAD(sort_number, 8, "0")'),
            ]);

        // The update reads the hierarchy with locks. Looking up the children through the order would read every position
        // of the order once per position, which takes seconds after other writes in the same transaction.
        $query = "
            WITH RECURSIVE position_hierarchy AS (
                SELECT
                    id,
                    parent_id,
                    order_id,
                    slug_position,
                    sort_number,
                    0 AS level
                FROM
                    order_positions
                WHERE
                    order_id = ? AND parent_id IS NULL

                UNION ALL

                SELECT /*+ INDEX(c order_positions_parent_id_deleted_at_index) */
                    c.id,
                    c.parent_id,
                    c.order_id,
                    CONCAT(p.slug_position, '.', LPAD(c.sort_number, 8, '0')) AS slug_position,
                    c.sort_number,
                    p.level + 1 AS level
                FROM
                    position_hierarchy p
                JOIN
                    order_positions c ON p.id = c.parent_id AND c.order_id = ?
            )

            UPDATE order_positions op,
                   position_hierarchy ph
            SET op.slug_position = ph.slug_position
            WHERE op.id = ph.id
              AND op.order_id = ?
              AND op.parent_id IS NOT NULL;
        ";

        DB::statement($query, [
            $this->getKey(),
            $this->getKey(),
            $this->getKey(),
        ]);

        return $this;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('invoice')
            ->acceptsMimeTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/xml', 'text/xml'])
            ->singleFile()
            ->readOnly();

        $this->addMediaCollection('final-invoice')
            ->acceptsMimeTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/xml', 'text/xml'])
            ->singleFile()
            ->readOnly();

        $this->addMediaCollection('refund')
            ->acceptsMimeTypes(['application/pdf', 'image/jpeg', 'image/png', 'application/xml', 'text/xml'])
            ->singleFile()
            ->readOnly();

        $this->addMediaCollection('payment-reminders')
            ->acceptsMimeTypes(['application/pdf'])
            ->readOnly();

        $this->addMediaCollection('signature')
            ->acceptsMimeTypes(['image/jpeg', 'image/png'])
            ->useDisk('local')
            ->readOnly();
    }

    public function requiresForeignTransfer(): bool
    {
        $currencyIso = $this->currency?->iso
            ?? resolve_static(Currency::class, 'default')?->iso
            ?? 'EUR';

        return strtoupper($currencyIso) !== 'EUR'
            || ! Sepa::isSepaIban(data_get($this->payeeBankDetails(), 'iban'));
    }

    public function resolvePrintViews(): array
    {
        $printViews = $this->printableResolvePrintViews();

        // This has to be done this way, as this method is also called on order types settings with an empty order.
        if ($this->orderType?->order_type_enum->isPurchase()) {
            $printViews = array_intersect_assoc(
                $printViews,
                array_merge(['supplier-order' => SupplierOrder::class], static::$registeredPrintViews)
            );
        } else {
            $printViews = array_intersect_assoc(
                $printViews,
                array_merge(
                    [
                        'invoice' => Invoice::class,
                        'final-invoice' => FinalInvoice::class,
                        'proforma-invoice' => ProformaInvoice::class,
                        'offer' => Offer::class,
                        'order-confirmation' => OrderConfirmation::class,
                        'retoure' => Retoure::class,
                        'refund' => Refund::class,
                        'delivery-note' => DeliveryNote::class,
                        'cancellation-confirmation' => $this->orderType?->order_type_enum?->isSubscription()
                            ? CancellationConfirmation::class
                            : null,
                    ],
                    static::$registeredPrintViews
                )
            );
        }

        if ($this->orderType?->order_type_enum === OrderTypeEnum::Order) {
            $children = $this->children()
                ->whereHas('orderType', fn (Builder $query) => $query->whereNotIn(
                    'order_type_enum',
                    [
                        OrderTypeEnum::Refund->value,
                        OrderTypeEnum::Retoure->value,
                    ]
                ))
                ->pluck('invoice_number')
                ->toArray();

            if (
                $children
                && count($children) === count(array_filter($children))
            ) {
                // If all children have an invoice number, only show final invoice
                unset($printViews['invoice']);
            } elseif ($children) {
                // If the order has children, but not all have an invoice number, remove invoice and final invoice
                unset($printViews['invoice'], $printViews['final-invoice']);
            }
        } elseif ($this->orderType) {
            unset($printViews['final-invoice']);
        }

        if ($this->orderType?->order_type_enum === OrderTypeEnum::SplitOrder
            && $this->parent()
                ->whereRelation('orderType', 'order_type_enum', OrderTypeEnum::CollectiveOrder->value)
                ->exists()
        ) {
            unset($printViews['invoice'], $printViews['final-invoice']);
        }

        return array_intersect_key($printViews, array_flip($this->orderType?->print_layouts ?: []));
    }

    public function resolveMailableInvoiceAddress(): ?Address
    {
        return match (true) {
            filled($this->addressInvoice?->email_primary) => $this->addressInvoice,
            filled($this->contact?->invoiceAddress?->email_primary) => $this->contact->invoiceAddress,
            default => $this->contact?->mainAddress,
        };
    }

    public function resolveMailablePaymentReminderAddress(): ?Address
    {
        $paymentReminderAddress = $this->contact?->paymentReminderAddress;

        if (filled($paymentReminderAddress?->email_primary)) {
            return $paymentReminderAddress;
        }

        return $this->resolveMailableInvoiceAddress();
    }

    public function storesMediaPrivately(): bool
    {
        return true;
    }

    public function totalPaid(): string|float|int
    {
        $paid = $this->transactions()
            ->withPivot(['amount', 'order_currency_amount'])
            ->wherePivot('is_accepted', true)
            ->get()
            ->reduce(
                fn (string $carry, Transaction $transaction) => bcadd(
                    $carry,
                    $transaction->pivot->order_currency_amount ?? $transaction->pivot->amount,
                    9
                ),
                '0'
            );

        return bcadd($paid, $this->totalSettledByLedgerBookings(), 9);
    }

    /**
     * Ledger bookings pointing at this order settle it without a bank transaction,
     * e.g. an invoice paid directly by a loan. Their amount is always positive, so
     * the order type decides the direction it settles in. A booking that names the
     * accounts of an earlier one the other way round is its counter booking and
     * takes the settlement back.
     */
    public function totalSettledByLedgerBookings(): string
    {
        $settled = '0';
        $settlements = [];

        $ledgerBookings = $this->ledgerBookings()
            ->orderBy('id')
            ->get(['id', 'credit_ledger_account_id', 'debit_ledger_account_id', 'amount']);

        foreach ($ledgerBookings as $ledgerBooking) {
            $debit = $ledgerBooking->debit_ledger_account_id;
            $credit = $ledgerBooking->credit_ledger_account_id;
            $amount = $ledgerBooking->getRawOriginal('amount');

            if (isset($settlements[$credit][$debit])) {
                $settled = bcsub($settled, $amount, 9);

                continue;
            }

            $settlements[$debit][$credit] = true;
            $settled = bcadd($settled, $amount, 9);
        }

        return bcmul(
            $settled,
            $this->orderType?->order_type_enum?->multiplier() ?? '1',
            9
        );
    }

    public function toCalendarEvent(?array $info = null): array
    {
        $isEditable = ! $this->is_locked;

        return [
            'id' => $this->getKey(),
            'calendar_type' => $this->getMorphClass(),
            'title' => $this->getLabel(),
            'start' => $this->system_delivery_date?->toDateTimeString(),
            'end' => $this->system_delivery_date_end?->endOfDay()->toDateTimeString(),
            'status' => $this->state::$name ?? null,
            'description' => $this->header,
            'extendedProps' => [
                'appendTitle' => $this->state?->badge(),
                'modelUrl' => $this->getUrl(),
                'modelLabel' => $this->getLabel(),
            ],
            'allDay' => true,
            'editable' => $isEditable,
            'startEditable' => $isEditable,
            'durationEditable' => $isEditable,
            'is_editable' => $isEditable,
            'is_public' => false,
            'is_repeatable' => false,
        ];
    }

    // Scope (this specific method needs to be public because of implemented interface)
    public function scopeInTimeframe(
        Builder $builder,
        Carbon|string $start,
        Carbon|string $end,
        ?array $info = null
    ): void {
        $builder->where(function (Builder $query) use ($start, $end): void {
            $query
                ->whereBetween('system_delivery_date', [$start, $end])
                ->orWhereBetween('system_delivery_date_end', [$start, $end])
                ->orWhere(function (Builder $query) use ($start, $end): void {
                    $query->where('system_delivery_date', '<=', $end)
                        ->where('system_delivery_date_end', '>=', $start);
                });
        });

        if ($orderTypeId = data_get($info, 'order_type_id')) {
            $builder->where('order_type_id', $orderTypeId);
        }
    }

    // Attributes
    protected function discountPercentage(): Attribute
    {
        return Attribute::get(
            fn (mixed $value, array $attributes) => diff_percentage(
                data_get($attributes, 'total_base_discounted_net_price') ?? '0',
                data_get($attributes, 'total_net_price') ?? '0'
            )
        );
    }

    // Scopes
    protected function scopePaid(Builder $query): Builder
    {
        return $query
            ->whereNotNull('invoice_number')
            ->whereNotState('payment_state', Open::class);
    }

    protected function scopePurchase(Builder $query): Builder
    {
        return $query->whereHas(
            'orderType',
            fn (Builder $query) => $query->whereIn(
                'order_type_enum',
                array_filter(OrderTypeEnum::cases(), fn (OrderTypeEnum $enum) => $enum->isPurchase())
            )
        );
    }

    protected function scopeRevenue(Builder $query): Builder
    {
        return $query->whereHas(
            'orderType',
            fn (Builder $query) => $query->whereIn(
                'order_type_enum',
                array_filter(OrderTypeEnum::cases(), fn (OrderTypeEnum $enum) => ! $enum->isPurchase())
            )
        );
    }

    protected function scopeUnpaid(Builder $query): Builder
    {
        return $query
            ->whereNotNull('invoice_number')
            ->whereNotState('payment_state', Paid::class)
            ->whereNot('balance', 0);
    }

    protected function scopeWhereHasMailableInvoiceAddress(Builder $query): Builder
    {
        return $query
            ->with(['addressInvoice', 'contact.mainAddress', 'contact.invoiceAddress'])
            ->where(fn (Builder $query) => $query
                ->whereHas(
                    'addressInvoice',
                    fn (Builder $query) => $query->whereNotNull('email_primary')
                )
                ->orWhereHas('contact', fn (Builder $query) => $query
                    ->whereHas(
                        'invoiceAddress',
                        fn (Builder $query) => $query->whereNotNull('email_primary')
                    )
                    ->orWhereHas(
                        'mainAddress',
                        fn (Builder $query) => $query->whereNotNull('email_primary')
                    )
                )
            );
    }

    protected function scopeWhereHasMailablePaymentReminderAddress(Builder $query): Builder
    {
        return $query
            ->with(['contact.paymentReminderAddress'])
            ->where(fn (Builder $query) => $query
                ->whereHas('contact', fn (Builder $query) => $query
                    ->whereHas(
                        'paymentReminderAddress',
                        fn (Builder $query) => $query->whereNotNull('email_primary')
                    )
                    ->orWhereHas(
                        'invoiceAddress',
                        fn (Builder $query) => $query->whereNotNull('email_primary')
                    )
                    ->orWhereHas(
                        'mainAddress',
                        fn (Builder $query) => $query->whereNotNull('email_primary')
                    )
                )
                ->orWhereHas(
                    'addressInvoice',
                    fn (Builder $query) => $query->whereNotNull('email_primary')
                )
            );
    }

    protected function scopeWherePaymentReminderDueWithoutMailableAddress(Builder $query): Builder
    {
        return $query
            ->wherePaymentReminderOpen()
            ->whereNot(fn (Builder $query) => $query->whereHasMailablePaymentReminderAddress())
            ->whereDate('payment_reminder_next_date', '<=', now()->toDateString());
    }

    protected function scopeWherePaymentReminderEligible(Builder $query): Builder
    {
        return $query
            ->wherePaymentReminderOpen()
            ->whereHasMailablePaymentReminderAddress();
    }

    protected function scopeWherePaymentReminderOpen(Builder $query): Builder
    {
        $remindableOrderTypes = collect(OrderTypeEnum::cases())
            ->filter(fn (OrderTypeEnum $case) => ! $case->isPurchase()
                && bccomp($case->multiplier(), '1') === 0
            )
            ->map(fn (OrderTypeEnum $case) => $case->value)
            ->all();

        return $query
            ->whereNotNull('invoice_number')
            ->where('is_locked', true)
            ->where('balance', '>', 0)
            ->whereNotState('payment_state', [Paid::class, InPayment::class, InOpenPaymentRun::class])
            ->whereHas(
                'orderType',
                fn (Builder $query) => $query->whereIn('order_type_enum', $remindableOrderTypes)
            )
            // Direct debit invoices are collected by us, so they only become
            // remindable once at least one debit run for them has failed.
            ->where(fn (Builder $query) => $query
                ->whereRelation('paymentType', 'is_direct_debit', false)
                ->orWhereHas(
                    'paymentRuns',
                    fn (Builder $query) => $query
                        ->where('payment_run_type_enum', PaymentRunTypeEnum::DirectDebit)
                        ->where('state', NotSuccessful::$name)
                )
            );
    }

    protected function scopeWherePaymentReminderDue(Builder $query): Builder
    {
        return $query
            ->wherePaymentReminderEligible()
            ->whereDate('payment_reminder_next_date', '<=', now()->toDateString());
    }

    // Protected methods
    /**
     * Rounding every rate on its own can miss the rounded vat of the whole order by a
     * cent once shipping is split over several rates. The missing cents go to the rates
     * with the largest rounding remainder, so the vat totals add up to the order.
     */
    protected function balanceRoundedTotalVats(Collection $positionsByVatRate): void
    {
        $exactVats = $positionsByVatRate->mapWithKeys(
            fn (OrderPosition $item): array => [
                (string) ($item->vat_rate_id ?? $item->vat_rate_percentage) => bcmul(
                    $item->total_net_price ?? 0,
                    $item->vat_rate_percentage,
                    9
                ),
            ]
        );
        $totalVats = collect($this->total_vats);
        $exactTotalVat = $exactVats->reduce(fn (string $carry, string $vat): string => bcadd($carry, $vat, 9), '0');
        $roundedTotalVat = $totalVats
            ->reduce(fn (string $carry, array $vat): string => bcadd($carry, $vat['total_vat_price'], 9), '0');
        $cents = bcmul(bcsub(bcround($exactTotalVat, 2), $roundedTotalVat, 9), 100, 0);

        if (bccomp($cents, 0) === 0) {
            return;
        }

        $isMissing = bccomp($cents, 0) === 1;
        $remainders = $totalVats->map(
            fn (array $vat): string => bcsub(
                $exactVats->get((string) ($vat['vat_rate_id'] ?? $vat['vat_rate_percentage'])) ?? 0,
                $vat['total_vat_price'],
                9
            )
        );
        $indexes = ($isMissing ? $remainders->sortDesc() : $remainders->sort())
            ->keys()
            ->take((int) ltrim($cents, '-'));
        $step = $isMissing ? '0.01' : '-0.01';

        $this->total_vats = $totalVats
            ->map(fn (array $vat, int $index): array => $indexes->contains($index)
                ? array_merge($vat, ['total_vat_price' => bcadd($vat['total_vat_price'], $step, 2)])
                : $vat
            )
            ->toArray();
    }

    protected function makeAllSearchableUsing(Builder $query): Builder
    {
        return $query->with(
            [
                'addresses',
            ]
        );
    }

    // Orders with a negative multiplier store their amounts negative, a flat discount has to reduce the absolute amount
    protected function signedFlatDiscount(Discount $discount, int $multiplier): string
    {
        return bccomp($multiplier, -1) === 0
            ? bcmul(bcabs((string) $discount->discount), -1, 9)
            : (string) $discount->discount;
    }
}
