<?php

namespace FluxErp\Models;

use Carbon\Carbon;
use FluxErp\Actions\FluxAction;
use FluxErp\Actions\Lead\UpdateLead;
use FluxErp\Casts\Money;
use FluxErp\Contracts\Calendarable;
use FluxErp\Contracts\Targetable;
use FluxErp\Traits\HasStates;
use FluxErp\Traits\Model\Calendar\HasCalendarEvents;
use FluxErp\Traits\Model\Categorizable;
use FluxErp\Traits\Model\Commentable;
use FluxErp\Traits\Model\Communicatable;
use FluxErp\Traits\Model\HasFrontendAttributes;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasRecordOrigin;
use FluxErp\Traits\Model\HasTags;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\SoftDeletes;
use FluxErp\Traits\Model\Trackable;
use FluxErp\Traits\Scout\Searchable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class Lead extends FluxModel implements Calendarable, HasMedia, InteractsWithDataTables, Targetable
{
    use Categorizable, Commentable, Communicatable, HasCalendarEvents, HasFrontendAttributes, HasPackageFactory,
        HasRecordOrigin, HasStates, HasTags, HasUserModification, HasUuid, InteractsWithMedia, LogsActivity, Searchable,
        SoftDeletes, Trackable;

    protected $guarded = [
        'id',
    ];

    protected static function booted(): void
    {
        static::saving(function (Lead $lead): void {
            $lead->expected_gross_profit_percentage = $lead->expected_revenue && $lead->expected_gross_profit
                ? bcround(bcdiv($lead->expected_gross_profit, $lead->expected_revenue), 4)
                : 0;

            if ($lead->isDirty('lead_state_id')) {
                if (! is_null(($probability = $lead->leadState()->value('probability_percentage')))) {
                    $lead->probability_percentage = $probability;
                }

                $isClosed = $lead->leadState()
                    ->where(
                        fn (Builder $query) => $query
                            ->where('is_won', true)
                            ->orWhere('is_lost', true)
                    )
                    ->exists();

                if ($isClosed && is_null($lead->closed_at)) {
                    $lead->closed_at = now();
                    $lead->closed_by = auth()->user()
                        ? auth()->user()->getMorphClass() . ':' . auth()->id()
                        : null;
                } elseif (! $isClosed) {
                    $lead->closed_at = null;
                    $lead->closed_by = null;
                }
            }

            if ($lead->isDirty('probability_percentage') || $lead->isDirty('expected_gross_profit')) {
                $lead->recalculateWeightedGrossProfit();
            }

            if ($lead->isDirty('probability_percentage') || $lead->isDirty('expected_revenue')) {
                $lead->recalculateWeightedRevenue();
            }
        });
    }

    // Public static methods
    public static function aggregateColumns(string $type): array
    {
        return match ($type) {
            'count' => ['id'],
            'sum' => [
                'expected_revenue',
                'expected_gross_profit',
                'weighted_gross_profit',
                'weighted_revenue',
            ],
            'avg' => [
                'expected_revenue',
                'expected_gross_profit',
                'score',
                'weighted_gross_profit',
                'weighted_revenue',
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

    public static function fromCalendarEvent(array $event, string $action): FluxAction
    {
        return UpdateLead::make([
            'id' => data_get($event, 'id'),
            'name' => data_get($event, 'title'),
            'start' => data_get($event, 'start'),
            'end' => data_get($event, 'end'),
            'description' => data_get($event, 'description'),
        ]);
    }

    public static function ownerColumns(): array
    {
        return [
            'user_id',
            'created_by',
            'updated_by',
        ];
    }

    public static function timeframeColumns(): array
    {
        return [
            'start',
            'end',
            'closed_at',
            'created_at',
            'updated_at',
        ];
    }

    public static function toCalendar(): array
    {
        return [
            'id' => Str::of(static::class)->replace('\\', '.')->toString(),
            'modelType' => morph_alias(static::class),
            'name' => __('Leads'),
            'color' => '#a800b7',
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
            'start' => 'date:Y-m-d',
            'end' => 'date:Y-m-d',
            'closed_at' => 'datetime',
            'expected_revenue' => Money::class,
            'expected_gross_profit' => Money::class,
        ];
    }

    // Relations
    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class);
    }

    public function addressRecommendedBy(): BelongsTo
    {
        return $this->belongsTo(Address::class, 'recommended_by_address_id');
    }

    public function contact(): HasOneThrough
    {
        return $this->hasOneThrough(Contact::class, Address::class);
    }

    public function leadLossReason(): BelongsTo
    {
        return $this->belongsTo(LeadLossReason::class);
    }

    public function leadState(): BelongsTo
    {
        return $this->belongsTo(LeadState::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // Public methods
    public function allowsMediaAccess(): bool
    {
        return user_can_access_route('sales.lead.id');
    }

    public function broadcastOn(string $event): array
    {
        return array_merge(
            Arr::wrap(parent::broadcastOn($event)),
            $this->recordBroadcastChannels(User::class, [
                $this->user_id,
                data_get($this->getPrevious(), 'user_id'),
            ])
        );
    }

    public function getAvatarUrl(): ?string
    {
        return null;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getLabel(): ?string
    {
        return $this->name;
    }

    public function getUrl(): ?string
    {
        return route('sales.lead.id', $this->getKey());
    }

    public function recalculateWeightedGrossProfit(): void
    {
        if (! is_null($this->probability_percentage) && ! is_null($this->expected_gross_profit)) {
            $this->weighted_gross_profit = bcmul(
                $this->probability_percentage,
                $this->expected_gross_profit
            );
        }
    }

    public function recalculateWeightedRevenue(): void
    {
        if (! is_null($this->probability_percentage) && ! is_null($this->expected_revenue)) {
            $this->weighted_revenue = bcmul(
                $this->probability_percentage,
                $this->expected_revenue
            );
        }
    }

    public function storesMediaPrivately(): bool
    {
        return true;
    }

    public function toCalendarEvent(?array $info = null): array
    {
        return [
            'id' => $this->id,
            'calendar_type' => $this->getMorphClass(),
            'title' => $this->name,
            'start' => ($this->start ?? $this->created_at)->toDateTimeString(),
            'end' => $this->end?->endOfDay()->toDateTimeString(),
            'status' => $this->leadState()->value('name'),
            'description' => $this->description,
            'extendedProps' => [
                'modelUrl' => $this->getUrl(),
                'modelLabel' => $this->getLabel(),
            ],
            'allDay' => true,
            'is_editable' => true,
            'is_public' => false,
            'is_repeatable' => false,
        ];
    }

    // Scopes
    public function scopeInTimeframe(
        Builder $builder,
        Carbon|string $start,
        Carbon|string $end,
        ?array $info = null
    ): void {
        $builder->where(function (Builder $query) use ($start, $end): void {
            $query
                ->whereBetween('start', [$start, $end])
                ->orWhereBetween('end', [$start, $end])
                ->orWhere(function (Builder $query) use ($start, $end): void {
                    $query->where('start', '<=', $end)
                        ->where('end', '>=', $start);
                })
                ->orWhere(function (Builder $query) use ($start, $end): void {
                    $query->whereNull('start')
                        ->whereNull('end')
                        ->whereBetween('created_at', [$start, $end]);
                });
        });
    }
}
