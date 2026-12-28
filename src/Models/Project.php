<?php

namespace FluxErp\Models;

use Carbon\Carbon;
use FluxErp\Actions\Project\UpdateProject;
use FluxErp\Casts\TimeDuration;
use FluxErp\Contracts\Calendarable;
use FluxErp\Contracts\IsSubscribable;
use FluxErp\Models\Pivots\OrderProject;
use FluxErp\States\Project\ProjectState;
use FluxErp\Traits\HasStates;
use FluxErp\Traits\Model\Commentable;
use FluxErp\Traits\Model\Filterable;
use FluxErp\Traits\Model\HasFrontendAttributes;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasParentChildRelations;
use FluxErp\Traits\Model\HasSerialNumberRange;
use FluxErp\Traits\Model\HasTags;
use FluxErp\Traits\Model\HasTenantAssignment;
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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;

class Project extends FluxModel implements Calendarable, HasMedia, InteractsWithDataTables, IsSubscribable
{
    use Commentable, Filterable, HasFrontendAttributes, HasPackageFactory, HasParentChildRelations,
        HasSerialNumberRange, HasStates, HasTags, HasTenantAssignment, HasUserModification, HasUuid, InteractsWithMedia,
        LogsActivity, Mentionable, SoftDeletes, Trackable;
    use Searchable {
        Searchable::scoutIndexSettings as baseScoutIndexSettings;
    }

    protected static string $iconName = 'briefcase';

    protected ?string $detailRouteName = 'projects.id';

    protected static function booted(): void
    {
        static::creating(function (Project $project): void {
            if (! $project->project_number) {
                $project->getSerialNumber('project_number');
            }
        });
    }

    // Public static methods
    public static function fromCalendarEvent(array $event, string $action = 'update'): UpdateProject
    {
        return UpdateProject::make([
            'id' => data_get($event, 'id'),
            'name' => data_get($event, 'title'),
            'start_date' => data_get($event, 'start'),
            'end_date' => data_get($event, 'end'),
            'description' => data_get($event, 'description'),
        ]);
    }

    public static function scoutIndexSettings(): ?array
    {
        return static::baseScoutIndexSettings() ?? [
            'filterableAttributes' => [
                'parent_id',
                'state',
            ],
        ];
    }

    public static function toCalendar(): array
    {
        return [
            'id' => Str::of(static::class)->replace('\\', '.')->toString(),
            'modelType' => morph_alias(static::class),
            'name' => __('Projects'),
            'color' => '#813d9c',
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
            'end_date' => 'date:Y-m-d',
            'state' => ProjectState::class,
            'time_budget' => TimeDuration::class,
        ];
    }

    // Relations
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function supplementaryOrders(): BelongsToMany
    {
        return $this->belongsToMany(Order::class, 'order_project')
            ->using(OrderProject::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    // Public methods
    public function calculateProgress(): void
    {
        $taskCount = $this->tasks()->count();
        $this->progress = $taskCount
            ? bcdiv($this->tasks()->sum('progress'), $taskCount)
            : 0;
        $this->total_cost = $this->tasks()->sum('total_cost');

        $this->save();

        if ($this->order) {
            $this->order->calculateMargin()->save();
        }
    }

    public function getAvatarUrl(): ?string
    {
        return $this->getFirstMediaUrl('avatar', 'thumb')
            ?: $this->contact?->getFirstMediaUrl('avatar', 'thumb')
                ?: static::icon()->getUrl();
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getLabel(): ?string
    {
        return $this->name . ' (' . $this->project_number . ')';
    }

    public function getUrl(): ?string
    {
        return $this->detailRoute();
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
            'end' => $this->end_date?->endOfDay()->toDateTimeString(),
            'status' => $this->state::$name,
            'description' => $this->description,
            'extendedProps' => [
                'appendTitle' => $this->state->badge(),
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
                ->whereBetween('start_date', [$start, $end])
                ->orWhereBetween('end_date', [$start, $end])
                ->orWhere(function (Builder $query) use ($start, $end): void {
                    $query->where('start_date', '<=', $end)
                        ->where('end_date', '>=', $start);
                })
                ->orWhere(function (Builder $query) use ($start, $end): void {
                    $query->whereNull('start_date')
                        ->whereNull('end_date')
                        ->whereBetween('created_at', [$start, $end]);
                });
        });
    }
}
