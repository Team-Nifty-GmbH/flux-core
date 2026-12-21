<?php

namespace FluxErp\Models;

use Carbon\Carbon;
use Exception;
use FluxErp\Actions\Address\UpdateAddress;
use FluxErp\Contracts\Calendarable;
use FluxErp\Contracts\OffersPrinting;
use FluxErp\Contracts\Targetable;
use FluxErp\Enums\SalutationEnum;
use FluxErp\Models\Pivots\AddressAddressType;
use FluxErp\Models\Pivots\AddressAddressTypeOrder;
use FluxErp\Models\Pivots\AddressSerialNumber;
use FluxErp\States\Address\AdvertisingState;
use FluxErp\Support\Collection\AddressCollection;
use FluxErp\Traits\HasStates;
use FluxErp\Traits\Model\Calendar\HasCalendars;
use FluxErp\Traits\Model\Commentable;
use FluxErp\Traits\Model\Communicatable;
use FluxErp\Traits\Model\Filterable;
use FluxErp\Traits\Model\HasCart;
use FluxErp\Traits\Model\HasDefaultTargetableColumns;
use FluxErp\Traits\Model\HasFrontendAttributes;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasTags;
use FluxErp\Traits\Model\HasTenantAssignment;
use FluxErp\Traits\Model\HasTenants;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\Mentionable;
use FluxErp\Traits\Model\MonitorsQueue;
use FluxErp\Traits\Model\Notifiable;
use FluxErp\Traits\Model\Printable;
use FluxErp\Traits\Model\SoftDeletes;
use FluxErp\Traits\Scout\Searchable;
use FluxErp\View\Printing\Address\AddressLabel;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use Spatie\Permission\Traits\HasRoles;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class Address extends FluxAuthenticatable implements Calendarable, HasLocalePreference, HasMedia, InteractsWithDataTables, OffersPrinting, Targetable
{
    use Commentable, Communicatable, Filterable, HasCalendars, HasCart, HasDefaultTargetableColumns,
        HasFrontendAttributes, HasPackageFactory, HasRoles, HasStates, HasTags, HasTenantAssignment, HasTenants,
        HasUserModification, HasUuid, InteractsWithMedia, LogsActivity, Mentionable, MonitorsQueue, Notifiable, Printable,
        SoftDeletes;
    use Searchable {
        Searchable::scoutIndexSettings as baseScoutIndexSettings;
    }

    public static string $iconName = 'user';

    protected ?string $detailRouteName = 'contacts.id?';

    protected $appends = [
        'country_name',
    ];

    protected $guarded = [
        'id',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected static function booted(): void
    {
        static::saving(function (Address $address): void {
            if ($address->isDirty('lastname')
                || $address->isDirty('firstname')
                || $address->isDirty('company')
            ) {
                $name = [
                    $address->company,
                    trim($address->firstname . ' ' . $address->lastname),
                ];

                $address->name = implode(', ', array_filter($name)) ?: null;
            }
        });

        static::saved(function (Address $address): void {
            Cache::forget('morph_to:' . $address->getMorphClass() . ':' . $address->id);

            $contactUpdates = [];
            $addressesUpdates = [];
            if ($address->wasChanged('contact_id')) {
                $previousContactId = data_get($address->getPrevious(), 'contact_id');
                if (! $oldContactHasAddresses = resolve_static(Address::class, 'query')
                    ->where('contact_id', $previousContactId)
                    ->exists()
                ) {
                    resolve_static(Contact::class, 'query')
                        ->whereKey($previousContactId)
                        ->first()
                        ?->delete();
                }

                // Updates that need to be done (address itself, old contact and its addresses)
                $addressUpdates = [];
                $oldContactUpdates = [];
                $oldContactAddressesUpdates = [];
                $firstAddressId = resolve_static(Address::class, 'query')
                    ->where('contact_id', $previousContactId)
                    ->value('id');
                $storedFlags = resolve_static(Address::class, 'query')
                    ->whereKey($address->getKey())
                    ->first(['is_main_address', 'is_invoice_address', 'is_delivery_address']);

                if (data_get($address->getPrevious(), 'is_main_address') ?? $storedFlags->is_main_address) {
                    $oldContactUpdates['main_address_id'] = $firstAddressId;
                    $oldContactAddressesUpdates['is_main_address'] = true;

                    if (! $address->wasChanged('is_main_address')) {
                        $addressUpdates['is_main_address'] = false;
                    }
                }

                if (data_get($address->getPrevious(), 'is_invoice_address') ?? $storedFlags->is_invoice_address) {
                    $oldContactUpdates['invoice_address_id'] = $firstAddressId;
                    $oldContactAddressesUpdates['is_invoice_address'] = true;

                    if (! $address->wasChanged('is_invoice_address')) {
                        $addressUpdates['is_invoice_address'] = false;
                    }
                }

                if (data_get($address->getPrevious(), 'is_delivery_address') ?? $storedFlags->is_delivery_address) {
                    $oldContactUpdates['delivery_address_id'] = $firstAddressId;
                    $oldContactAddressesUpdates['is_delivery_address'] = true;

                    if (! $address->wasChanged('is_delivery_address')) {
                        $addressUpdates['is_delivery_address'] = false;
                    }
                }

                // Update address is_main_address, is_invoice_address, is_delivery_address if it's moved to another contact
                if ($addressUpdates) {
                    resolve_static(Address::class, 'query')
                        ->whereKey($address->getKey())
                        ->update($addressUpdates);
                }

                // Update old contact and its addresses
                if ($oldContactUpdates && $oldContactHasAddresses) {
                    resolve_static(Contact::class, 'query')
                        ->whereKey($previousContactId)
                        ->update($oldContactUpdates);

                    resolve_static(Address::class, 'query')
                        ->whereKey($firstAddressId)
                        ->update($oldContactAddressesUpdates);

                    if (array_key_exists('main_address_id', $oldContactUpdates)) {
                        resolve_static(Contact::class, 'query')
                            ->whereKey($previousContactId)
                            ->first()
                            ?->searchable();
                    }
                }
            }

            if (($address->wasRecentlyCreated || $address->wasChanged('is_main_address'))
                && $address->is_main_address
            ) {
                $contactUpdates += [
                    'main_address_id' => $address->id,
                ];

                $addressesUpdates += [
                    'is_main_address' => false,
                ];
            }

            if (($address->wasRecentlyCreated || $address->wasChanged('is_invoice_address'))
                && $address->is_invoice_address
            ) {
                $contactUpdates += [
                    'invoice_address_id' => $address->id,
                ];

                $addressesUpdates += [
                    'is_invoice_address' => false,
                ];
            }

            if (($address->wasRecentlyCreated || $address->wasChanged('is_delivery_address'))
                && $address->is_delivery_address
            ) {
                $contactUpdates += [
                    'delivery_address_id' => $address->id,
                ];

                $addressesUpdates += [
                    'is_delivery_address' => false,
                ];
            }

            if (($address->wasRecentlyCreated || $address->wasChanged('is_payment_reminder_address'))
                && $address->is_payment_reminder_address
            ) {
                resolve_static(Address::class, 'query')
                    ->whereKeyNot($address->getKey())
                    ->where('contact_id', $address->contact_id)
                    ->where('is_payment_reminder_address', true)
                    ->update(['is_payment_reminder_address' => false]);
            }

            if ($contactUpdates) {
                resolve_static(Contact::class, 'query')
                    ->whereKey($address->contact_id)
                    ->update($contactUpdates);

                resolve_static(Address::class, 'query')
                    ->whereKeyNot($address->getKey())
                    ->where('contact_id', $address->contact_id)
                    ->update($addressesUpdates);
            }

            if ($address->is_main_address
                && ($address->wasRecentlyCreated || $address->wasChanged())
            ) {
                resolve_static(Contact::class, 'query')
                    ->whereKey($address->contact_id)
                    ->first()
                    ?->searchable();
            }

            if ($address->wasRecentlyCreated
                || $address->wasChanged(['country_id', 'contact_id', 'is_delivery_address', 'is_main_address'])
            ) {
                resolve_static(Contact::class, 'query')
                    ->whereKey(array_filter([
                        $address->contact_id,
                        data_get($address->getPrevious(), 'contact_id'),
                    ]))
                    ->get()
                    ->each(fn (Contact $contact) => $contact->syncCountryTaxExemption());
            }
        });

        static::deleted(function (Address $address): void {
            if (! resolve_static(Address::class, 'query')
                ->where('contact_id', $address->contact_id)
                ->exists()
            ) {
                $contact = resolve_static(Contact::class, 'query')
                    ->whereKey($address->contact_id)
                    ->first();

                if ($contact && ! $contact->isInCascadingDeletes()) {
                    $contact->delete();
                }

                return;
            }

            $contactUpdates = [];
            $addressUpdates = [];

            $mainAddressId = $address->contact()
                ->value('main_address_id');
            $mainAddress = resolve_static(Address::class, 'query')
                ->where('contact_id', $address->contact_id)
                ->orderByRaw('id = ' . ($mainAddressId ?? 0) . ' DESC')
                ->first(['id', 'is_main_address', 'is_invoice_address', 'is_delivery_address']);

            if ($mainAddress->getKey() !== $mainAddressId) {
                $contactUpdates += [
                    'main_address_id' => $mainAddress->id,
                ];

                $addressUpdates += [
                    'is_main_address' => true,
                ];
            }

            if ($address->is_invoice_address) {
                $contactUpdates += [
                    'invoice_address_id' => $mainAddress->id,
                ];

                $addressUpdates += [
                    'is_invoice_address' => true,
                ];
            }

            if ($address->is_delivery_address) {
                $contactUpdates += [
                    'delivery_address_id' => $mainAddress->id,
                ];

                $addressUpdates += [
                    'is_delivery_address' => true,
                ];
            }

            if ($contactUpdates) {
                resolve_static(Contact::class, 'query')
                    ->whereKey($address->contact_id)
                    ->update($contactUpdates);

                $mainAddress->update($addressUpdates);

                $address->updateQuietly(array_fill_keys(array_keys($addressUpdates), false));
            }
        });
    }

    // Public static methods
    public static function findAddressByEmail(string $email): ?Address
    {
        $address = null;
        if ($email) {
            $address = resolve_static(Address::class, 'query')
                ->with('contact')
                ->where('email_primary', $email)
                ->first();

            if (! $address) {
                $address = resolve_static(ContactOption::class, 'query')
                    ->with(['contact', 'address'])
                    ->where('value', $email)
                    ->first()
                    ?->address;
            }

            if (! $address) {
                $address = resolve_static(Address::class, 'query')
                    ->with('contact')
                    ->where('url', 'like', '%' . Str::after($email, '@'))
                    ->first();
            }
        }

        return $address;
    }

    public static function fromCalendarEvent(array $event, string $action = 'update'): UpdateAddress
    {
        $currentAddress = static::query()
            ->whereKey(data_get($event, 'id'))
            ->first();

        return UpdateAddress::make([
            'id' => data_get($event, 'id'),
            'date_of_birth' => Carbon::parse(data_get($event, 'start'))
                ->setYear($currentAddress->date_of_birth->year),
        ]);
    }

    public static function scoutIndexSettings(): ?array
    {
        return static::baseScoutIndexSettings() ?? [
            'filterableAttributes' => [
                'is_main_address',
                'contact_id',
            ],
        ];
    }

    public static function toCalendar(): array
    {
        return [
            'id' => Str::of(static::class)->replace('\\', '.')->toString(),
            'modelType' => morph_alias(static::class),
            'name' => __('Birthdays'),
            'color' => '#dd2c2c',
            'resourceEditable' => false,
            'hasRepeatableEvents' => false,
            'isPublic' => false,
            'isShared' => false,
            'permission' => 'owner',
            'group' => 'other',
            'isVirtual' => true,
        ];
    }

    protected function casts(): array
    {
        return [
            'salutation' => SalutationEnum::class,
            'date_of_birth' => 'date',
            'password' => 'hashed',
            'search_aliases' => 'array',
            'advertising_state' => AdvertisingState::class,
            'has_formal_salutation' => 'boolean',
            'is_delivery_address' => 'boolean',
            'is_invoice_address' => 'boolean',
            'is_main_address' => 'boolean',
            'is_payment_reminder_address' => 'boolean',
            'is_active' => 'boolean',
            'can_login' => 'boolean',
        ];
    }

    // Relations
    public function addressTypeOrders(): BelongsToMany
    {
        return $this->belongsToMany(Order::class, 'address_address_type_order')
            ->using(AddressAddressTypeOrder::class)
            ->withPivot('address_type_id');
    }

    public function addressTypes(): BelongsToMany
    {
        return $this->belongsToMany(AddressType::class, 'address_address_type')
            ->using(AddressAddressType::class);
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            Category::class,
            'categorizable',
            'categorizable_id',
            'category_id',
            'contact_id',
            'id'
        )
            ->wherePivot('categorizable_type', morph_alias(Contact::class));
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function contactOptions(): HasMany
    {
        return $this->hasMany(ContactOption::class);
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function industries(): BelongsToMany
    {
        return $this->belongsToMany(
            Industry::class,
            'contact_industry',
            'contact_id',
            'industry_id',
            'contact_id',
            'id'
        );
    }

    public function language(): BelongsTo
    {
        return $this->belongsTo(Language::class);
    }

    public function leadRecommendations(): HasMany
    {
        return $this->hasMany(Lead::class, 'recommended_by_address_id');
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    public function orders(): BelongsToMany
    {
        return $this->belongsToMany(Order::class, 'address_address_type_order')
            ->using(AddressAddressTypeOrder::class)
            ->withPivot('address_type_id');
    }

    public function ordersDeliveryAddress(): HasMany
    {
        return $this->hasMany(Order::class, 'address_delivery_id');
    }

    public function ordersInvoiceAddress(): HasMany
    {
        return $this->hasMany(Order::class, 'address_invoice_id');
    }

    public function priceList(): HasOneThrough
    {
        return $this->hasOneThrough(
            PriceList::class,
            Contact::class,
            'id',
            'id',
            'contact_id',
            'price_list_id'
        );
    }

    public function serialNumbers(): BelongsToMany
    {
        return $this->belongsToMany(SerialNumber::class, 'address_serial_number')
            ->using(AddressSerialNumber::class);
    }

    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(
            Tenant::class,
            'contact_tenant',
            'contact_id',
            'tenant_id',
            'contact_id',
            'id'
        );
    }

    public function tickets(): MorphMany
    {
        return $this->morphMany(Ticket::class, 'authenticatable');
    }

    // Public methods
    /**
     * Get the channels that model events should broadcast on.
     *
     * @param  string  $event
     */
    public function broadcastOn($event): array
    {
        return array_merge(
            Arr::wrap(parent::broadcastOn($event)),
            $this->recordBroadcastChannels(Contact::class, [$this->contact_id])
        );
    }

    public function detailRouteParams(): array
    {
        return [
            'id' => $this->contact_id,
            'address' => $this->id,
        ];
    }

    /**
     * @throws Exception
     */
    public function getAvatarUrl(): ?string
    {
        return $this->contact?->getAvatarUrl();
    }

    public function getDescription(): ?string
    {
        return implode(', ', $this->postal_address);
    }

    public function getEmailTemplateModelType(): ?string
    {
        return morph_alias(static::class);
    }

    public function getLabel(): ?string
    {
        return $this->name;
    }

    public function getPrintViews(): array
    {
        return [
            'address-label' => AddressLabel::class,
        ];
    }

    public function getUrl(): ?string
    {
        return $this->detailRoute();
    }

    public function newCollection(array $models = []): Collection
    {
        return app(AddressCollection::class, ['items' => $models]);
    }

    /**
     * Get the preferred locale of the entity.
     */
    public function preferredLocale(): ?string
    {
        return $this->language?->language_code;
    }

    public function routeNotificationForMail(): ?string
    {
        return $this->email ?? $this->email_primary;
    }

    public function salutation(): ?string
    {
        $this->loadMissing('language');

        return resolve_static(
            SalutationEnum::class,
            'salutation',
            [
                'case' => $this->salutation?->value ?? SalutationEnum::NoSalutation,
                'address' => $this,
                'locale' => $this->preferredLocale(),
            ]
        );
    }

    public function storesMediaPrivately(): bool
    {
        return true;
    }

    public function toCalendarEvent(?array $info = null): array
    {
        $currentBirthday = null;
        $start = Carbon::parse(data_get($info, 'start'));
        $end = Carbon::parse(data_get($info, 'end'));
        $birthday = $this->date_of_birth->format('m-d');

        while ($start->lessThanOrEqualTo($end)) {
            if ($start->format('m-d') === $birthday) {
                $currentBirthday = $start;
                break;
            }

            $start->addDay();
        }

        if ($start->gt($end)) {
            $currentBirthday = null;
        }

        if (is_null($currentBirthday)) {
            return [];
        }

        $age = $currentBirthday->year - $this->date_of_birth->year;

        $name = <<<HTML
            <i class="ph ph-gift"></i>
            <span>$this->name ($age)</span>
        HTML;

        return [
            'id' => $this->id,
            'calendar_type' => $this->getMorphClass(),
            'title' => $name,
            'start' => $currentBirthday->toDateString(),
            'end' => $currentBirthday->toDateString(),
            'editable' => false,
            'allDay' => true,
            'is_editable' => false,
            'is_public' => false,
        ];
    }

    // Scope (this specific method needs to be public because of implemented interface)
    public function scopeInTimeframe(
        Builder $builder,
        Carbon|string $start,
        Carbon|string $end,
        ?array $info = null
    ): void {
        $start = $start ? Carbon::parse($start) : null;
        $end = $end ? Carbon::parse($end) : null;

        $yearEnd = null;
        $yearStart = null;

        if ($start && $end) {
            if ($start->greaterThan($end)) {
                $var = $start;
                $start = $end;
                $end = $var;
            }

            if ($start->year !== $end->year) {
                $yearEnd = '1231';
                $yearStart = '0101';
            }
        }

        $builder
            ->when($start && $end, fn (Builder $builder) => $builder
                ->where(function (Builder $query) use ($start, $end, $yearEnd, $yearStart): void {
                    $query
                        ->whereRaw(
                            "REPLACE(SUBSTR(date_of_birth, 6), '-', '') BETWEEN ? AND ?",
                            [
                                $start->format('md'),
                                $yearEnd ?? $end->format('md'),
                            ]
                        )
                        ->when($yearStart, fn (Builder $query) => $query
                            ->orWhereRaw(
                                "REPLACE(SUBSTR(date_of_birth, 6), '-', '') BETWEEN ? AND ?",
                                [
                                    $yearStart,
                                    $end->format('md'),
                                ]
                            )
                        );
                })
            )
            ->when($start && ! $end, function (Builder $builder) use ($start): void {
                $builder->whereRaw("REPLACE(SUBSTR(date_of_birth, 6), '-', '') >= ?", [
                    $start->format('md'),
                ]);
            })
            ->when(! $start && $end, function (Builder $builder) use ($end): void {
                $builder->whereRaw("REPLACE(SUBSTR(date_of_birth, 6), '-', '') <= ?", [
                    $end->format('md'),
                ]);
            });
    }

    // Attributes
    protected function countryName(): Attribute
    {
        return Attribute::get(
            fn () => $this->country?->is_default ? null : $this->country?->name
        );
    }

    protected function mailAddresses(): Attribute
    {
        return Attribute::get(
            fn () => array_unique(
                array_filter(
                    array_merge(
                        [$this->email_primary],
                        $this->contactOptions
                            ->where('type', 'email')
                            ->pluck('value')
                            ->toArray()
                    )
                )
            )
        );
    }

    protected function postalAddress(): Attribute
    {
        return Attribute::get(
            fn (mixed $value, array $attributes) => array_values(
                array_filter([
                    $attributes['company'] ?? null,
                    trim(($attributes['firstname'] ?? '') . ' ' . ($attributes['lastname'] ?? '')),
                    $attributes['addition'] ?? null,
                    $attributes['street'] ?? null,
                    trim(($attributes['zip'] ?? '') . ' ' . ($attributes['city'] ?? '')),
                    $this->country_name,
                ])
            )
        );
    }
}
