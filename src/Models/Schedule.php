<?php

namespace FluxErp\Models;

use Carbon\CarbonInterface;
use Cron\CronExpression;
use DateTimeInterface;
use FluxErp\Enums\FrequenciesEnum;
use FluxErp\Enums\RepeatableTypeEnum;
use FluxErp\Models\Pivots\OrderSchedule;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\SoftDeletes;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

class Schedule extends FluxModel
{
    use HasUserModification, HasUuid, LogsActivity, SoftDeletes;

    protected static function booted(): void
    {
        static::saving(function (Schedule $schedule): void {
            if (
                is_null($schedule->cron_expression)
                || ($schedule->isDirty('cron') && ! $schedule->isDirty('cron_expression'))
            ) {
                $schedule->cron_expression = resolve_static(
                    static::class,
                    'cronExpression',
                    [$schedule->cron]
                );
            }
        });
    }

    public static function applyCron(Event $event, ?array $cron): Event
    {
        foreach (data_get($cron, 'methods') ?? [] as $key => $method) {
            if (! $method) {
                continue;
            }

            if (! blank($parameters = data_get($cron, 'parameters.' . $key))) {
                $event = $event->{$method}(...$parameters);
            } else {
                $event = $event->{$method}();
            }
        }

        return $event;
    }

    public static function cronExpression(?array $cron): ?string
    {
        if (! data_get($cron, 'methods.basic')) {
            return null;
        }

        return resolve_static(
            static::class,
            'applyCron',
            [
                app(Event::class, [
                    'mutex' => app(CacheEventMutex::class),
                    'command' => '',
                ]),
                $cron,
            ]
        )
            ->expression;
    }

    public static function nextRunAfter(CronExpression $cron, DateTimeInterface $runDate): Carbon
    {
        $nextRun = Carbon::instance($cron->getNextRunDate($runDate));

        $isSamePeriod = $cron->getExpression(CronExpression::DAY) === 'L'
            ? $nextRun->isSameMonth($runDate)
            : $nextRun->isSameDay($runDate);

        return ! $cron->isDue($runDate)
            && $isSamePeriod
            && ! static::runsSeveralTimesADay($cron, $nextRun)
            ? Carbon::instance($cron->getNextRunDate($nextRun))
            : $nextRun;
    }

    /**
     * The end of the period that starts on $start, based on the schedule frequency.
     *
     * Single source of truth for consumers that derive a period from a schedule
     * (e.g. the subscription performance period and the schedule preview), so all
     * always agree. lastDayOfMonth is handled explicitly because Laravel bakes a
     * fixed day-of-month into the cron expression, which is unreliable in short months.
     */
    public static function performancePeriodEnd(CarbonInterface $start, ?array $cron, ?string $cronExpression): Carbon
    {
        $start = Carbon::instance($start);

        if (data_get($cron, 'methods.basic') === FrequenciesEnum::LastDayOfMonth->value) {
            $end = $start->copy()->endOfMonth();

            // A period inherited from before this calculation existed can start on the last
            // day of a month, which would collapse it to that single day. Billing the next
            // month end instead keeps the period non-empty and puts the following one back
            // on the first of a month.
            return $end->isSameDay($start)
                ? $start->copy()->addMonthNoOverflow()->endOfMonth()
                : $end;
        }

        if ($cronExpression) {
            return Carbon::instance(
                (new CronExpression($cronExpression))
                    ->getNextRunDate($start->endOfDay()->toDateTime())
            )
                ->subDay();
        }

        return $start;
    }

    public static function runCron(?array $cron, string $cronExpression): CronExpression
    {
        if (data_get($cron, 'methods.basic') !== FrequenciesEnum::LastDayOfMonth->value) {
            return new CronExpression($cronExpression);
        }

        $parts = explode(' ', $cronExpression);
        $parts[2] = 'L';

        return new CronExpression(implode(' ', $parts));
    }

    /**
     * A run outside the cron rhythm stands in for the next tick on the same day only when
     * the cron runs at most once a day. Otherwise that tick is a new occurrence.
     */
    public static function runsSeveralTimesADay(CronExpression $cron, DateTimeInterface $tick): bool
    {
        return Carbon::instance($cron->getNextRunDate($tick))
            ->lessThan(Carbon::instance($tick)->addDay());
    }

    protected function casts(): array
    {
        return [
            'type' => RepeatableTypeEnum::class,
            'cron' => 'array',
            'parameters' => 'array',
            'due_at' => 'datetime',
            'ends_at' => 'datetime',
            'last_success' => 'datetime',
            'last_run' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    // Relations
    public function orders(): BelongsToMany
    {
        return $this->belongsToMany(Order::class, 'order_schedule')
            ->using(OrderSchedule::class);
    }
}
