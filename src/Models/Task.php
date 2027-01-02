<?php

namespace FluxErp\Models;

use Carbon\Carbon;
use FluxErp\Actions\Task\UpdateTask;
use FluxErp\Casts\Money;
use FluxErp\Casts\TimeDuration;
use FluxErp\Contracts\Calendarable;
use FluxErp\Contracts\IsSubscribable;
use FluxErp\Contracts\Targetable;
use FluxErp\Models\Pivots\OrderPositionTask;
use FluxErp\Models\Pivots\TaskUser;
use FluxErp\States\Task\TaskState;
use FluxErp\Support\Scout\ScoutCustomize;
use FluxErp\Traits\HasStates;
use FluxErp\Traits\Model\Categorizable;
use FluxErp\Traits\Model\Commentable;
use FluxErp\Traits\Model\Filterable;
use FluxErp\Traits\Model\HasFrontendAttributes;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasTags;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\Mentionable;
use FluxErp\Traits\Model\SoftDeletes;
use FluxErp\Traits\Model\Trackable;
use FluxErp\Traits\Scout\Searchable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media as MediaLibraryMedia;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class Task extends FluxModel implements Calendarable, HasMedia, InteractsWithDataTables, IsSubscribable, Targetable
{
    use Categorizable, Commentable, Filterable, HasFrontendAttributes, HasPackageFactory, HasStates, HasTags,
        HasUserModification, HasUuid, InteractsWithMedia, LogsActivity, Mentionable, SoftDeletes, Trackable;
    use Searchable {
        Searchable::scoutIndexSettings as baseScoutIndexSettings;
    }

    protected ?string $detailRouteName = 'tasks.id';

    protected static function booted(): void
    {
        static::saving(function (Task $task): void {
            if ($task->state && $task->state::$isEndState) {
                $task->progress = 1;
            }

            if ($task->isDirty('state')) {
                if ($task->state && $task->state::$isEndState) {
                    $task->resolved_at ??= now();
                } else {
                    $task->resolved_at = null;
                }
            }

            $timezone = data_get(auth()->user(), 'timezone')
                ?? config('flux.display_timezone')
                ?? config('app.timezone');

            if ($task->start_date) {
                $startDate = $task->start_date->copy()->shiftTimezone($timezone);
                $newStartDatetime = ($task->start_time
                    ? $startDate->setTimeFromTimeString($task->start_time)
                    : $startDate->startOfDay()
                )
                    ->setTimezone(config('app.timezone'));

                if ($task->start_datetime?->timestamp !== $newStartDatetime->timestamp) {
                    $task->start_reminder_sent_at = null;
                }

                $task->start_datetime = $newStartDatetime;
            } else {
                $task->start_time = null;
                $task->start_datetime = null;
                $task->start_reminder_sent_at = null;
            }

            if ($task->due_date) {
                $dueDate = $task->due_date->copy()->shiftTimezone($timezone);
                $newDueDatetime = ($task->due_time
                    ? $dueDate->setTimeFromTimeString($task->due_time)
                    : $dueDate->endOfDay()
                )
                    ->setTimezone(config('app.timezone'));

                if ($task->due_datetime?->timestamp !== $newDueDatetime->timestamp) {
                    $task->due_reminder_sent_at = null;
                }

                $task->due_datetime = $newDueDatetime;
            } else {
                $task->due_time = null;
                $task->due_datetime = null;
                $task->due_reminder_sent_at = null;
            }
        });

        static::saved(function (Task $task): void {
            if (! $task->wasRecentlyCreated
                && ! $task->wasChanged(['project_id', 'state', 'progress', 'total_cost'])
            ) {
                return;
            }

            if ($task->wasChanged('project_id')) {
                $task->unsetRelation('project');

                resolve_static(Project::class, 'query')
                    ->whereKey($task->getOriginal('project_id'))
                    ->first()
                    ?->calculateProgress();
            }

            $task->project?->calculateProgress();
        });

        static::deleted(function (Task $task): void {
            $task->project?->calculateProgress();
        });

        static::restored(function (Task $task): void {
            $task->project?->calculateProgress();
        });
    }

    // Public static methods
    public static function aggregateColumns(string $type): array
    {
        return match ($type) {
            'count' => ['id'],
            'avg', 'sum' => [
                'time_budget',
                'budget',
                'total_cost',
            ],
            default => [],
        };
    }

    public static function aggregateTypes(): array
    {
        return [
            'count',
            'avg',
            'sum',
        ];
    }

    public static function fromCalendarEvent(array $event, string $action = 'update'): UpdateTask
    {
        return UpdateTask::make([
            'id' => data_get($event, 'id'),
            'name' => data_get($event, 'title'),
            'start_date' => data_get($event, 'start'),
            'due_date' => data_get($event, 'end'),
            'description' => data_get($event, 'description'),
        ]);
    }

    public static function ownerColumns(): array
    {
        return [
            'responsible_user_id',
            'created_by',
            'updated_by',
        ];
    }

    public static function scoutIndexSettings(): ?array
    {
        return static::baseScoutIndexSettings() ?? [
            'filterableAttributes' => [
                'project_id',
                'state',
            ],
        ];
    }

    public static function timeframeColumns(): array
    {
        return [
            'start_date',
            'due_date',
            'created_at',
            'updated_at',
        ];
    }

    public static function toCalendar(): array
    {
        return [
            'id' => Str::of(static::class)->replace('\\', '.')->toString(),
            'modelType' => morph_alias(static::class),
            'name' => __('Tasks'),
            'color' => '#877ae6',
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
            'start_date' => 'date:Y-m-d',
            'start_reminder_sent_at' => 'datetime',
            'due_date' => 'date:Y-m-d',
            'due_reminder_sent_at' => 'datetime',
            'start_datetime' => 'datetime',
            'due_datetime' => 'datetime',
            'state' => TaskState::class,
            'time_budget' => TimeDuration::class,
            'total_cost' => Money::class,
            'resolved_at' => 'datetime',
            'has_due_reminder' => 'boolean',
            'has_start_reminder' => 'boolean',
        ];
    }

    // Relations
    public function model(): MorphTo
    {
        return $this->morphTo('model');
    }

    public function orderPosition(): BelongsTo
    {
        return $this->belongsTo(OrderPosition::class);
    }

    public function orderPositions(): BelongsToMany
    {
        return $this->belongsToMany(OrderPosition::class, 'order_position_task')
            ->using(OrderPositionTask::class)
            ->withPivot('amount');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_user')
            ->using(TaskUser::class);
    }

    // Public methods
    public function broadcastOn(string $event): array
    {
        return array_merge(
            Arr::wrap(parent::broadcastOn($event)),
            $this->recordBroadcastChannels(User::class, [
                $this->responsible_user_id,
                data_get($this->getPrevious(), 'responsible_user_id'),
                ...match ($event) {
                    'created', 'trashed' => [],
                    default => $this->relationLoaded('users')
                        ? $this->users->modelKeys()
                        : resolve_static(TaskUser::class, 'query')
                            ->where('task_id', $this->getKey())
                            ->pluck('user_id')
                            ->all(),
                },
            ])
        );
    }

    public function costColumn(): string
    {
        return 'total_cost';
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
        return $this->id . ' - ' . $this->name . ($this->project ? ' (' . $this->project->name . ')' : '');
    }

    public function getUrl(): ?string
    {
        return $this->detailRoute();
    }

    /**
     * @throws \Spatie\Image\Exceptions\InvalidManipulation
     */
    public function registerMediaConversions(?MediaLibraryMedia $media = null): void
    {
        $this->addMediaConversion('thumb')
            ->fit(Fit::Max, 368, 232)
            ->optimize()
            ->nonQueued()
            ->performOnCollections('files');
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
            'start' => ($this->start_date ?? $this->created_at)->toDateTimeString(),
            'end' => $this->due_date?->endOfDay()->toDateTimeString(),
            'status' => $this->state::$name,
            'description' => $this->description,
            'extendedProps' => [
                'appendTitle' => $this->state->badge(),
                'modelUrl' => $this->getUrl(),
                'modelLabel' => $this->getLabel(),
            ],
            'allDay' => false,
            'is_editable' => true,
            'is_public' => false,
            'is_repeatable' => false,
        ];
    }

    public function toSearchableArray(): array
    {
        return ScoutCustomize::make($this)
            ->with('project:id,project_number,name')
            ->toSearchableArray();
    }

    // Scopes
    public function scopeAssignedTo(Builder $builder, int $userId): void
    {
        $builder->whereRelation('users', 'users.id', $userId);
    }

    public function scopeInTimeframe(
        Builder $builder,
        Carbon|string $start,
        Carbon|string $end,
        ?array $info = null
    ): void {
        $builder->where(function (Builder $query) use ($start, $end): void {
            $query
                ->whereBetween('start_date', [$start, $end])
                ->orWhereBetween('due_date', [$start, $end])
                ->orWhere(function (Builder $query) use ($start, $end): void {
                    $query->where('start_date', '<=', $end)
                        ->where('due_date', '>=', $start);
                })
                ->orWhere(function (Builder $query) use ($start, $end): void {
                    $query->whereNull('start_date')
                        ->whereNull('due_date')
                        ->whereBetween('created_at', [$start, $end]);
                });
        });
    }
}
