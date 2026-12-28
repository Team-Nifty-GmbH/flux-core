<?php

namespace FluxErp\Models;

use Carbon\Carbon;
use FluxErp\Actions\CalendarEvent\CancelCalendarEvent;
use FluxErp\Actions\CalendarEvent\CreateCalendarEvent;
use FluxErp\Actions\CalendarEvent\DeleteCalendarEvent;
use FluxErp\Actions\CalendarEvent\ReactivateCalendarEvent;
use FluxErp\Actions\CalendarEvent\UpdateCalendarEvent;
use FluxErp\Actions\FluxAction;
use FluxErp\Casts\MorphTo as MorphToCast;
use FluxErp\Contracts\Targetable;
use FluxErp\Enums\CalendarEventStatusEnum;
use FluxErp\Helpers\Helper;
use FluxErp\Support\MediaLibrary\MediaAccess;
use FluxErp\Traits\Model\HasDefaultTargetableColumns;
use FluxErp\Traits\Model\HasPackageFactory;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\ReadableInSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;

class CalendarEvent extends FluxModel implements HasMedia, Targetable
{
    use HasDefaultTargetableColumns, HasPackageFactory, HasUserModification, HasUuid, InteractsWithMedia,
        LogsActivity, ReadableInSearch;

    protected static function booted(): void
    {
        static::updating(function (CalendarEvent $model): void {
            if ($model->isDirty(['start', 'excluded'])) {
                $model->excluded = array_values(array_unique(array_map(
                    fn (string $item) => Carbon::parse($item)
                        ->setTimeFromTimeString($model->start->toTimeString())
                        ->toDateTimeString(),
                    $model->excluded ?? []
                ))) ?: null;
            }
        });
    }

    // Public static methods
    public static function fromCalendarEvent(array $event, string $action): ?FluxAction
    {
        return match ($action) {
            'create' => CreateCalendarEvent::make($event),
            'update' => UpdateCalendarEvent::make($event),
            'delete' => DeleteCalendarEvent::make($event),
            'cancel' => CancelCalendarEvent::make($event),
            'reactivate' => ReactivateCalendarEvent::make($event),
            default => null,
        };
    }

    public static function timeframeColumns(): array
    {
        return [
            'start',
            'end',
            'created_at',
            'updated_at',
        ];
    }

    protected function casts(): array
    {
        return [
            'start' => 'datetime',
            'end' => 'datetime',
            'status' => CalendarEventStatusEnum::class,
            'repeat_start' => 'datetime',
            'repeat_end' => 'datetime',
            'excluded' => 'array',
            'cancelled' => 'array',
            'is_all_day' => 'boolean',
            'has_taken_place' => 'boolean',
            'extended_props' => 'array',
            'cancelled_at' => 'datetime',
            'cancelled_by' => resolve_static(MorphToCast::class, 'class') . ':name',
        ];
    }

    // Relations
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class);
    }

    public function model(): MorphTo
    {
        return $this->morphTo('model');
    }

    // Public methods
    public function allowsMediaAccess(): bool
    {
        return resolve_static(static::class, 'query')
            ->whereKey($this->getKey())
            ->readable()
            ->exists()
            || ($this->model_type && resolve_static(
                MediaAccess::class,
                'allowsRecord',
                ['modelType' => $this->model_type, 'modelId' => $this->model_id]
            ));
    }

    public function fromCalendarEventObject(array $calendarEvent): static
    {
        $mappedArray = [];

        foreach ($calendarEvent as $key => $value) {
            $mappedArray[Str::snake($key)] = $value;
        }

        $mappedArray['is_all_day'] = $calendarEvent['allDay'] ?? false;

        foreach ($mappedArray['extended_props'] ?? [] as $key => $value) {
            $mappedArray[Str::snake($key)] = $mappedArray[Str::snake($key)] ?? $value;
        }

        if ($mappedArray['has_repeats'] ?? false) {
            // Build repeat string
            if (in_array($mappedArray['unit'], ['days', 'years'])
                || ($mappedArray['unit'] === 'months' && ($mappedArray['monthly'] ?? false) === 'day')
            ) {
                $mappedArray['repeat'] = '+' . $mappedArray['interval'] . ' ' . $mappedArray['unit'];
            } elseif ($mappedArray['unit'] === 'weeks') {
                $mappedArray['repeat'] = implode(',', array_map(
                    fn ($item) => 'next ' . $item . ' +' . $mappedArray['interval'] - 1 . ' ' . $mappedArray['unit'],
                    array_intersect(
                        array_map(
                            fn ($item) => Carbon::parse($mappedArray['start'])->addDays($item)->format('D'),
                            range(0, 6)
                        ),
                        $mappedArray['weekdays'],
                    )
                ));
            } elseif ($mappedArray['unit'] === 'months') {
                $mappedArray['repeat'] = $mappedArray['monthly'] . ' '
                    . Carbon::parse($mappedArray['start'])->format('D') . ' of +'
                    . $mappedArray['interval'] . ' ' . $mappedArray['unit'];
            }
        }

        switch ($mappedArray['repeat_radio']) {
            case 'repeat_end':
                $mappedArray['recurrences'] = null;
                break;
            case 'recurrences':
                $mappedArray['repeat_end'] = null;
                break;
            default:
                $mappedArray['recurrences'] = null;
                $mappedArray['repeat_end'] = null;
                break;
        }

        $this->fill($mappedArray);

        return $this;
    }

    public function storesMediaPrivately(): bool
    {
        return true;
    }

    public function toCalendarEventObject(array $attributes = []): array
    {
        $extendedProps = array_filter($this->extended_props ?? [], fn (mixed $item) => ! is_array($item));

        // The calendar renders appendTitle as markup, a stored value is plain text.
        if (is_string(data_get($extendedProps, 'appendTitle'))) {
            $extendedProps['appendTitle'] = e($extendedProps['appendTitle']);
        }

        $attributes = array_merge(
            [
                'calendar_type' => $this->calendar()->value('model_type'),
                'extendedProps' => $extendedProps,
                'is_cancelled' => $this->isCancelled,
            ],
            $attributes
        );

        $customProperties = array_map(
            fn ($item) => array_merge($item, ['value' => null]),
            $this->calendar()->value('custom_properties') ?? []
        );

        if ($this->repeat) {
            $repeat = resolve_static(Helper::class, 'parseRepeatStringToArray', [$this->repeat]);

            $attributes = array_merge($this->baseDates, $attributes);
        }

        $calendarEventObject = array_merge(
            [
                'id' => data_get($this->attributes, 'id', $this->uuid),
                'calendar_id' => $this->calendar_id,
                'model_type' => $this->model_type,
                'model_id' => $this->model_id,
                'start' => $this->start->format('Y-m-d\TH:i:s.u'),
                'end' => $this->end?->format('Y-m-d\TH:i:s.u'),
                'title' => $this->title,
                'description' => $this->description,
                'location' => $this->location,
                'reminder_minutes' => $this->reminder_minutes,
                'repeat_end' => $this->repeat_end?->format('Y-m-d'),
                'recurrences' => $this->recurrences,
                'allDay' => $this->is_all_day,
                'has_taken_place' => $this->has_taken_place,
                'editable' => ! $this->calendar?->is_public && ! $this->isCancelled,
                'is_editable' => ! $this->calendar?->is_public && ! $this->isCancelled,
                'is_public' => $this->calendar?->is_public ?? false,
                'status' => $this->status?->value ?? CalendarEventStatusEnum::Busy,
                'interval' => $repeat['interval'] ?? null,
                'unit' => $repeat['unit'] ?? null,
                'weekdays' => $repeat['weekdays'] ?? [],
                'monthly' => $repeat['monthly'] ?? 'day',
                'repeat_radio' => $this->repeat_end ? 'repeat_end' : ($this->recurrences ? 'recurrences' : null),
            ],
            $attributes
        );

        $calendarEventObject['customProperties'] = Arr::keyBy(
            array_filter($this->extended_props ?? [], fn ($item) => is_array($item)),
            'name'
        );

        foreach ($customProperties as $customProperty) {
            if (! array_key_exists($customProperty['name'], $calendarEventObject['customProperties'])) {
                $calendarEventObject['customProperties'][$customProperty['name']] = $customProperty;
            }
        }

        return $calendarEventObject;
    }

    // Attributes
    protected function baseDates(): Attribute
    {
        return Attribute::get(function (mixed $value, array $attributes) {
            if (
                is_null(data_get($attributes, 'repeat'))
                || is_null(data_get($attributes, 'id'))
            ) {
                return [
                    'base_start' => data_get($attributes, 'start'),
                    'base_end' => data_get($attributes, 'end'),
                ];
            }

            $id = explode('|', data_get($attributes, 'id') ?? '')[0];

            $event = $this->newQuery()
                ->whereKey($id)
                ->first(['start', 'end'])
                ?->toArray();

            return [
                'base_start' => data_get($event, 'start'),
                'base_end' => data_get($event, 'end'),
            ];
        });
    }

    protected function isCancelled(): Attribute
    {
        return Attribute::get(function (mixed $value, array $attributes) {
            if (data_get($attributes, 'cancelled_at')) {
                return true;
            }

            if (data_get($attributes, 'repeat') && data_get($attributes, 'cancelled')) {
                return in_array(
                    data_get($attributes, 'start'),
                    json_decode(data_get($attributes, 'cancelled'), true)
                );
            }

            return false;
        });
    }

    protected function scopeReadable(Builder $query): void
    {
        $query->whereHas('calendar', fn (Builder $query) => $query->readable());
    }
}
