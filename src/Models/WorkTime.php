<?php

namespace FluxErp\Models;

use Carbon\Carbon;
use FluxErp\Actions\EmployeeDay\CloseEmployeeDay;
use FluxErp\Actions\WorkTime\UpdateWorkTime;
use FluxErp\Contracts\Calendarable;
use FluxErp\Contracts\Targetable;
use FluxErp\Enums\SurchargeTypeEnum;
use FluxErp\Models\Pivots\EmployeeDayWorkTime;
use FluxErp\Support\Calculation\Rounding;
use FluxErp\Traits\Model\Filterable;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasParentChildRelations;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\SoftDeletes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

class WorkTime extends FluxModel implements Calendarable, Targetable
{
    use Filterable, HasPackageFactory, HasParentChildRelations, HasUuid, LogsActivity, SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (WorkTime $workTime): void {
            $workTime->started_at = $workTime->started_at ?? now();
            // A work time booked for an employee without a login must not move to whoever is logged in.
            if (is_null($workTime->employee_id)) {
                $workTime->user_id = $workTime->user_id ?? auth()->id();
            }
        });

        static::saving(function (WorkTime $workTime): void {
            if ($workTime->isDirty('user_id') && ! is_null($workTime->user_id)) {
                $workTime->employee_id = resolve_static(Employee::class, 'query')
                    ->where('user_id', $workTime->user_id)
                    ->value('id');
            }

            if ($workTime->isDirty('employee_id')
                && ! is_null($workTime->employee_id)
                && is_null($workTime->user_id)
            ) {
                $workTime->user_id = resolve_static(User::class, 'query')
                    ->whereRelation('employee', 'id', $workTime->employee_id)
                    ->value('id');
            }

            // Calculate total_time_ms when started_at and ended_at are present
            if ($workTime->started_at && $workTime->ended_at) {
                $workTime->total_time_ms = bcsub(
                    $workTime->started_at->diffInMilliseconds($workTime->ended_at),
                    $workTime->paused_time_ms ?? 0,
                    0
                );

                // For pause entries, make the time negative
                if ($workTime->is_pause) {
                    $workTime->total_time_ms = bcmul($workTime->total_time_ms, -1, 0);
                }
            }

            if ($workTime->is_locked) {
                $workTime->calculateTotalCost();
            }
        });

        static::saved(function (WorkTime $workTime): void {
            if (($workTime->is_locked || $workTime->wasChanged('is_locked'))
                && ($workTime->wasRecentlyCreated
                    || $workTime->wasChanged(
                        ['trackable_type', 'trackable_id', 'total_cost', 'is_locked', 'deleted_at']
                    )
                )
            ) {
                if ($workTime->wasChanged(['trackable_type', 'trackable_id'])) {
                    $workTime->recalculateCostOf(
                        morph_to($workTime->getOriginal('trackable_type'), $workTime->getOriginal('trackable_id'))
                    );
                    $workTime->unsetRelation('model');
                }

                $workTime->recalculateCostOf($workTime->model);
            }

            $workTime->recalculateSurcharges();

            if ($workTime->is_daily_work_time) {
                $workTime->broadcastEvent('dailyUpdated', toEveryone: true);
            } else {
                $workTime->broadcastEvent('taskUpdated', toEveryone: true);
            }

            if ($workTime->employee_id
                && $workTime->is_daily_work_time
                && $workTime->is_locked
            ) {
                $date = $workTime->employeeDayDate($workTime->started_at);

                if (! $workTime->is_pause
                    || resolve_static(EmployeeDay::class, 'query')
                        ->where('employee_id', $workTime->employee_id)
                        ->where('date', $date)
                        ->exists()
                ) {
                    static::closeEmployeeDay($workTime->employee_id, $date);
                }

                if ($workTime->wasChanged(['started_at', 'employee_id'])) {
                    $originalEmployeeId = $workTime->getOriginal('employee_id');
                    $originalDate = $workTime->employeeDayDate($workTime->getOriginal('started_at'));

                    // Only a day that was closed before can hold the hours of this work time
                    if ($originalEmployeeId
                        && ($originalEmployeeId !== $workTime->employee_id || $originalDate !== $date)
                        && resolve_static(EmployeeDay::class, 'query')
                            ->where('employee_id', $originalEmployeeId)
                            ->where('date', $originalDate)
                            ->exists()
                    ) {
                        static::closeEmployeeDay($originalEmployeeId, $originalDate);
                    }
                }
            }
        });

        static::deleted(function (WorkTime $workTime): void {
            $workTime->recalculateSurcharges();

            if ($workTime->is_locked) {
                $workTime->recalculateCostOf($workTime->model);
            }

            if (! $workTime->employee_id
                || ! $workTime->is_daily_work_time
                || ! $workTime->is_locked
                || resolve_static(EmployeeDay::class, 'query')
                    ->where('employee_id', $workTime->employee_id)
                    ->where('date', $date = $workTime->employeeDayDate($workTime->started_at))
                    ->doesntExist()
            ) {
                return;
            }

            static::closeEmployeeDay($workTime->employee_id, $date);
        });
    }

    // Public static methods
    public static function aggregateColumns(string $type): array
    {
        return match ($type) {
            'count' => ['id'],
            'avg', 'sum' => [
                'paused_time_ms',
                'total_time_ms',
                'total_cost',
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

    public static function fromCalendarEvent(array $event, string $action = 'update'): UpdateWorkTime
    {
        return UpdateWorkTime::make([
            'id' => data_get($event, 'id'),
            'name' => data_get($event, 'title'),
            'started_at' => data_get($event, 'start'),
            'ended_at' => data_get($event, 'end'),
            'description' => data_get($event, 'description'),
        ]);
    }

    public static function getGenericChannelEvents(): array
    {
        return array_merge(
            parent::getGenericChannelEvents(),
            [
                'dailyUpdated',
                'taskUpdated',
            ]
        );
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
            'started_at',
            'ended_at',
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
            'color' => '#0891b2',
        ];

        return [
            array_merge(
                $bluePrint,
                [
                    'id' => base64_encode(morph_alias(static::class)),
                    'modelType' => morph_alias(static::class),
                    'name' => __('Work Times'),
                    'hasNoEvents' => true,
                    'children' => resolve_static(User::class, 'query')
                        ->where('is_active', true)
                        ->get()
                        ->map(function (User $user) use (&$calendars, $bluePrint) {
                            $key = $user->getMorphClass() . ':' . $user->getKey();

                            return array_merge(
                                $bluePrint,
                                [
                                    'id' => base64_encode($key),
                                    'parentId' => base64_encode(morph_alias(static::class)),
                                    'modelType' => morph_alias(static::class),
                                    'name' => $user->name,
                                    'color' => $user->color ?? '#0891b2',
                                    'hasNoEvents' => true,
                                    'children' => [
                                        array_merge(
                                            $bluePrint,
                                            [
                                                'id' => base64_encode($key . ':work_time'),
                                                'parentId' => $key,
                                                'modelType' => morph_alias(static::class),
                                                'name' => $user->name . ' (' . __('Work Time') . ')',
                                                'color' => $user->color ?? '#0891b2',
                                            ]
                                        ),
                                    ],
                                ]
                            );
                        })
                        ->toArray(),
                ]
            ),
        ];
    }

    protected static function closeEmployeeDay(int $employeeId, string $date): void
    {
        try {
            CloseEmployeeDay::make([
                'employee_id' => $employeeId,
                'date' => $date,
            ])
                ->validate()
                ->execute();
        } catch (Throwable) {
        }
    }

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'is_billable' => 'boolean',
            'is_daily_work_time' => 'boolean',
            'is_locked' => 'boolean',
            'is_pause' => 'boolean',
        ];
    }

    // Relations
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function employeeDays(): BelongsToMany
    {
        return $this->belongsToMany(EmployeeDay::class, 'employee_day_work_time')
            ->using(EmployeeDayWorkTime::class);
    }

    public function broadcastOn(string $event): array
    {
        return array_merge(
            Arr::wrap(parent::broadcastOn($event)),
            $this->recordBroadcastChannels(User::class, [$this->user_id])
        );
    }

    public function model(): MorphTo
    {
        return $this->morphTo('model', 'trackable_type', 'trackable_id');
    }

    public function orderPosition(): BelongsTo
    {
        return $this->belongsTo(OrderPosition::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function workTimeSurcharges(): HasMany
    {
        return $this->hasMany(WorkTimeSurcharge::class);
    }

    public function workTimeType(): BelongsTo
    {
        return $this->belongsTo(WorkTimeType::class);
    }

    // Public methods
    public function calculateTotalCost(): static
    {
        $this->total_cost = Rounding::round(
            bcmul(
                $this->user?->cost_per_hour ?? 0,
                bcdiv($this->total_time_ms, 3600000),
                9
            )
        );

        return $this;
    }

    public function calculateSurcharges(): void
    {
        $this->workTimeSurcharges()->delete();

        foreach ($this->getSurcharges() as $surcharge) {
            $this->workTimeSurcharges()->create($surcharge);
        }
    }

    public function getSurcharges(): array
    {
        if (! $this->employee_id
            || ! $this->is_daily_work_time
            || ! $this->is_locked
            || $this->is_pause
            || ! $this->ended_at
            || $this->trashed()
        ) {
            return [];
        }

        $types = resolve_static(WorkTimeSurchargeType::class, 'query')
            ->where('is_active', true)
            ->get();

        if ($types->isEmpty()) {
            return [];
        }

        // Windows, weekdays and holidays are local, all minutes count for the employee day.
        $timezone = config('flux.display_timezone') ?? config('app.timezone');
        $employeeDay = $this->employeeDayDate($this->started_at);

        // Cut the worked span into slices, so inside one slice every surcharge either applies or not.
        $segments = array_map(
            fn (array $segment): array => [
                $segment[0]->copy()->setTimezone($timezone),
                $segment[1]->copy()->setTimezone($timezone),
            ],
            $this->workedSegments()
        );
        $boundaries = [];
        foreach ($segments as [$from, $to]) {
            for ($day = $from->copy()->startOfDay(); $day->lt($to); $day->addDay()) {
                $boundaries[] = $day->copy();

                foreach ($types as $type) {
                    foreach ($type->timeBoundaries() as $time) {
                        $boundaries[] = $day->copy()->setTimeFromTimeString($time);
                    }
                }
            }
        }

        $locationId = $this->employee()->value('location_id');
        $hasHolidayType = $types->contains(
            fn (WorkTimeSurchargeType $type): bool => $type->surcharge_type_enum?->value === SurchargeTypeEnum::Holiday
        );
        $holidays = [];
        $seconds = [];

        foreach ($segments as [$from, $to]) {
            $cuts = collect($boundaries)
                ->filter(fn (Carbon $boundary) => $boundary->gt($from) && $boundary->lt($to))
                ->push($from, $to)
                ->sortBy(fn (Carbon $boundary) => $boundary->getTimestamp())
                ->values();

            for ($i = 0; $i < $cuts->count() - 1; $i++) {
                $start = $cuts[$i];
                $date = $start->toDateString();
                $holidays[$date] ??= $hasHolidayType && resolve_static(Holiday::class, 'query')
                    ->isHoliday($start, $locationId)
                    ->where('is_half_day', false)
                    ->exists();

                $types->filter(fn (WorkTimeSurchargeType $type) => $type->appliesAt($start, $holidays[$date]))
                    ->groupBy(fn (WorkTimeSurchargeType $type) => $type->group())
                    ->each(function (Collection $group) use ($start, $cuts, $i, &$seconds): void {
                        $type = $group->sortByDesc('percentage')->first();
                        $seconds[$type->getKey()] = ($seconds[$type->getKey()] ?? 0)
                            + $start->diffInSeconds($cuts[$i + 1]);
                    });
            }
        }

        // paused_time_ms has no position in the span, so it reduces every surcharge proportionally.
        $grossSeconds = array_sum(
            array_map(fn (array $segment): int => $segment[0]->diffInSeconds($segment[1]), $segments)
        );
        $netSeconds = max(0, bcsub($grossSeconds, bcdiv($this->paused_time_ms ?? 0, 1000, 3), 3));

        $surcharges = [];

        foreach ($seconds as $typeId => $typeSeconds) {
            $type = $types->find($typeId);
            $minutes = (int) bcround(
                bcdiv(bcmul($typeSeconds, $netSeconds, 3), bcmul($grossSeconds, 60), 9),
                0
            );

            if ($minutes === 0) {
                continue;
            }

            $surcharges[] = [
                'employee_id' => $this->employee_id,
                'work_time_surcharge_type_id' => $typeId,
                'date' => $employeeDay,
                'minutes' => $minutes,
                'percentage' => $type->percentage,
                'is_tax_free' => $type->is_tax_free,
            ];
        }

        return $surcharges;
    }

    /**
     * The employee day a work time counts for: the date of its start in the display timezone,
     * for a pause the date of its daily work time.
     */
    public function employeeDayDate(mixed $startedAt): string
    {
        if ($this->is_pause && $this->parent_id) {
            $startedAt = ($this->relationLoaded('parent')
                ? $this->parent?->started_at
                : $this->parent()->value('started_at')
            ) ?? $startedAt;
        }

        return Carbon::parse($startedAt)
            ->setTimezone(config('flux.display_timezone') ?? config('app.timezone'))
            ->toDateString();
    }

    /**
     * The start and end as they were first recorded, and every later change to the times, read from the activity log.
     * A recorded time is null when the log does not contain it (anymore).
     */
    public function timeHistory(): array
    {
        $recorded = ['started_at' => null, 'ended_at' => null];
        $corrections = [];

        foreach ($this->activitiesAsSubject->sortBy('id') as $activity) {
            // Entries written before activitylog v5 keep their values in properties.
            $logged = blank($activity->attribute_changes) ? $activity->properties : $activity->attribute_changes;
            $changes = [];

            foreach (array_keys($recorded) as $attribute) {
                if (! array_key_exists($attribute, data_get($logged, 'attributes') ?? [])) {
                    continue;
                }

                $old = data_get($logged, 'old.' . $attribute);
                $old = $old ? Carbon::parse($old)->setTimezone(config('app.timezone')) : null;
                $new = data_get($logged, 'attributes.' . $attribute);
                $new = $new ? Carbon::parse($new)->setTimezone(config('app.timezone')) : null;

                if (is_null($old) && is_null($recorded[$attribute])) {
                    // Clocking out fills the empty end, that is a recording as well.
                    $recorded[$attribute] = $new;
                } elseif ($old?->format('Y-m-d H:i') !== $new?->format('Y-m-d H:i')) {
                    // Edit forms work without seconds, losing them is no correction.
                    $changes[$attribute] = ['old' => $old, 'new' => $new];
                }
            }

            $oldPause = (int) data_get($logged, 'old.paused_time_ms');
            $newPause = (int) (data_get($logged, 'attributes.paused_time_ms') ?? $oldPause);

            if ($activity->event === 'updated' && $oldPause !== $newPause) {
                $changes['paused_time_ms'] = ['old' => $oldPause, 'new' => $newPause];
            }

            if ($changes || in_array($activity->event, ['deleted', 'restored'])) {
                $corrections[] = [
                    'event' => $activity->event,
                    'causer' => $activity->causer,
                    'created_at' => $activity->created_at,
                    'changes' => $changes,
                ];
            }
        }

        return array_merge($recorded, ['corrections' => $corrections]);
    }

    public function toCalendarEvent(?array $info = null): array
    {
        return [
            'id' => $this->id,
            'calendar_type' => $this->getMorphClass(),
            'title' => $this->user->name,
            'start' => $this->started_at->toDateTimeString(),
            'end' => $this->ended_at?->toDateTimeString(),
            'color' => $this->user->color ?? '#0891b2',
            'description' => $this->description,
            'allDay' => false,
            'editable' => ! $this->is_locked,
            'is_editable' => ! $this->is_locked,
            'is_public' => false,
            'is_repeatable' => false,
        ];
    }

    public function workedTimeMs(): int
    {
        $end = $this->ended_at ?? now();
        $pauseMs = 0;
        $pausedUntil = $this->started_at;

        // Overlapping pauses count once.
        foreach ($this->children->where('is_pause', true)->sortBy('started_at') as $pause) {
            $from = $pause->started_at->max($pausedUntil);
            $to = ($pause->ended_at ?? $end)->min($end);

            if ($to->gt($from)) {
                $pauseMs += $from->diffInMilliseconds($to);
                $pausedUntil = $to;
            }
        }

        return max(0, (int) ($this->started_at->diffInMilliseconds($end) - $pauseMs));
    }

    // Scopes
    public function scopeInTimeframe(
        Builder $builder,
        Carbon|string $start,
        Carbon|string $end,
        ?array $info = null
    ): void {
        $id = base64_decode(data_get($info, 'id') ?? '');
        if (! str_contains($id, ':')) {
            return;
        }

        $exploded = explode(':', $id);
        if (count($exploded) !== 3) {
            return;
        }

        $type = array_pop($exploded);
        $userId = array_pop($exploded);

        if ($start) {
            $builder->where('started_at', '>=', $start);
        }

        if ($end) {
            $builder->where('ended_at', '<=', $end);
        }

        $builder->where('user_id', $userId);

        if ($type && $this->hasNamedScope(Str::studly($type))) {
            $this->callNamedScope(Str::studly($type), ['builder' => $builder]);
        }
    }

    protected function recalculateCostOf(?Model $model): void
    {
        if (! $model
            || ! method_exists($model, 'costColumn')
            || ! $costColumn = $model->costColumn()
        ) {
            return;
        }

        if (method_exists($model, 'calculateMargin')) {
            $model->calculateMargin()->save();

            return;
        }

        $cost = $model->workTimes()
            ->where('is_locked', true)
            ->sum('total_cost');

        if (bccomp($cost, $model->{$costColumn} ?? 0, 2) === 0) {
            return;
        }

        $model->{$costColumn} = $cost;
        $model->save();
    }

    protected function recalculateSurcharges(): void
    {
        if (! $this->is_daily_work_time && ! $this->wasChanged('is_daily_work_time')) {
            return;
        }

        // A pause changes the surcharges of the work time it interrupts.
        if ($this->is_pause) {
            $this->parent?->calculateSurcharges();

            return;
        }

        $this->calculateSurcharges();
    }

    protected function scopeWorkTime(Builder $builder): void
    {
        $builder->where('is_daily_work_time', true)
            ->where('is_locked', true)
            ->where('is_pause', false);
    }

    /**
     * @return array<int, array{0: Carbon, 1: Carbon}>
     */
    protected function workedSegments(): array
    {
        $segments = [];
        $cursor = $this->started_at->copy();
        $pauses = $this->children()
            ->where('is_pause', true)
            ->whereNotNull('ended_at')
            ->orderBy('started_at')
            ->get(['started_at', 'ended_at']);

        foreach ($pauses as $pause) {
            $pauseStart = $pause->started_at->max($cursor)->min($this->ended_at);

            if ($pauseStart->gt($cursor)) {
                $segments[] = [$cursor, $pauseStart];
            }

            $cursor = $pause->ended_at->max($cursor)->min($this->ended_at);
        }

        if ($this->ended_at->gt($cursor)) {
            $segments[] = [$cursor, $this->ended_at->copy()];
        }

        return $segments;
    }
}
