<?php

namespace FluxErp\Console\Commands;

use Cron\CronExpression;
use FluxErp\Console\Scheduling\Repeatable as RepeatableInterface;
use FluxErp\Enums\FrequenciesEnum;
use FluxErp\Enums\RepeatableTypeEnum;
use FluxErp\Events\Scheduling\ScheduleTasksRegistered;
use FluxErp\Events\Scheduling\ScheduleTasksRegistering;
use FluxErp\Facades\Repeatable;
use FluxErp\Models\Schedule as ScheduleModel;
use FluxErp\Traits\Job\TracksSchedule;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduleRunCommand as BaseScheduleRunCommand;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Throwable;

class ScheduleRunCommand extends BaseScheduleRunCommand
{
    public function handle(Schedule $schedule, Dispatcher $dispatcher, Cache $cache, ExceptionHandler $handler): void
    {
        if ($this->laravel->isDownForMaintenance()) {
            parent::handle($schedule, $dispatcher, $cache, $handler);

            return;
        }

        $dispatcher->dispatch(new ScheduleTasksRegistering($schedule));

        $overdueEvents = [];
        $repeatables = resolve_static(ScheduleModel::class, 'query')
            ->where(fn (Builder $query) => $query->where('ends_at', '>', now()->toDateTimeString())
                ->orWhereNull('ends_at')
            )
            ->where(fn (Builder $query) => $query->whereRaw('recurrences > COALESCE(current_recurrence,0)')
                ->orWhereNull('recurrences')
            )
            ->whereNotNull('cron->methods->basic')
            ->where('is_active', true)
            ->get();
        foreach ($repeatables as $repeatable) {
            if (method_exists($repeatable->class, 'isRepeatable') && ! $repeatable->class::isRepeatable()) {
                continue;
            }

            if ($repeatable->due_at?->greaterThan(now())) {
                continue;
            }

            $event = $this->makeScheduleEvent(
                $schedule, $repeatable->type, $repeatable->class, $repeatable->parameters, $repeatable->getKey()
            );

            if (is_null($event)) {
                continue;
            }

            // Without a timezone of its own the schedule keeps running in app.timezone.
            $timezone = $repeatable->timezone ?? config('app.timezone');

            if ($repeatable->timezone) {
                $event->timezone($repeatable->timezone);
            }

            if (
                is_a($repeatable->class, RepeatableInterface::class, true)
                && $repeatable->class::withoutOverlapping()
            ) {
                $event->withoutOverlapping();
            }

            // Guard against duplicate execution by an overlapping schedule:run process.
            // withoutOverlapping only protects DURING execution; once the per-event
            // mutex is released a second scheduler tick (whose in-memory $repeatable
            // still has the past due_at) can pick the same row up and run it again.
            // Re-fetch from the DB and skip when last_run already covers the cron's
            // most recent past occurrence.
            $event->skip(function () use ($repeatable, $timezone): bool {
                if (! $repeatable->refresh()->last_run || ! $repeatable->cron_expression) {
                    return false;
                }

                try {
                    $previousOccurrence = Carbon::instance(
                        (new CronExpression($repeatable->cron_expression))
                            ->getPreviousRunDate(now($timezone)->toDateTime(), 0, true)
                    );
                } catch (Throwable) {
                    return false;
                }

                return $repeatable->last_run->greaterThanOrEqualTo($previousOccurrence);
            });

            $event = resolve_static(ScheduleModel::class, 'applyCron', [$event, $repeatable->cron]);

            if (data_get($repeatable->cron, 'methods.basic') === FrequenciesEnum::LastDayOfMonth->value) {
                $parts = explode(' ', $event->expression);
                $nextRunDate = now($timezone)->addMonthNoOverflow()->endOfMonth()
                    ->setTime((int) $parts[1], (int) $parts[0]);
            } else {
                $nextRunDate = resolve_static(
                    ScheduleModel::class,
                    'nextValidRunDate',
                    [new CronExpression($event->expression), $repeatable->cron, now($timezone)]
                );
            }

            $isOverdue = $repeatable->due_at
                && ! $event->isDue($this->laravel)
                && $repeatable->due_at->lessThan(now());

            // A due_at outside the between / unlessBetween window is no missed run, only a
            // date the scheduler never reaches. Move it to the next valid tick instead of
            // catching it up at the next moment the window opens.
            $dueAtOutsideWindow = $isOverdue && ! resolve_static(
                ScheduleModel::class,
                'passesTimeConstraint',
                [$repeatable->cron, $repeatable->due_at->copy()->setTimezone($timezone)]
            );

            // Mark event as overdue
            if ($isOverdue && ! $dueAtOutsideWindow) {
                $overdueEvents[] = $event;

                // Only skip past the natural next occurrence when due_at was NOT a
                // valid cron tick AND the next tick falls on the same day - that's the
                // legacy/migration case (e.g. yearlyOn at 06:00 with due_at at midnight)
                // where letting the regular scheduler fire would double-run today. For
                // schedules whose due_at IS a valid cron tick (hourly, everyTwoHours,
                // monthly, ...), or that run several times a day, the next future tick
                // is a NEW occurrence and must not be skipped.
                $dueAtMatchesCron = false;
                $runsSeveralTimesADay = false;
                try {
                    $cronExpression = new CronExpression($event->expression);
                    $dueAtMatchesCron = $cronExpression->isDue($repeatable->due_at->copy()->setTimezone($timezone));
                    $runsSeveralTimesADay = resolve_static(
                        ScheduleModel::class,
                        'runsSeveralTimesADay',
                        [$cronExpression, $nextRunDate]
                    );
                } catch (Throwable) {
                    // ignore - treat as no match
                }

                if (
                    ! $dueAtMatchesCron
                    && ! $runsSeveralTimesADay
                    && Carbon::instance($nextRunDate)->isSameDay(now($timezone))
                ) {
                    if (data_get($repeatable->cron, 'methods.basic') === FrequenciesEnum::LastDayOfMonth->value) {
                        $parts = explode(' ', $event->expression);
                        $nextRunDate = $nextRunDate->copy()->addMonthNoOverflow()->endOfMonth()
                            ->setTime((int) $parts[1], (int) $parts[0]);
                    } else {
                        $nextRunDate = resolve_static(
                            ScheduleModel::class,
                            'nextValidRunDate',
                            [new CronExpression($event->expression), $repeatable->cron, $nextRunDate]
                        );
                    }
                }
            }

            // The cron is evaluated in the schedule timezone, due_at is stored in app.timezone.
            $nextRunDate = Carbon::instance($nextRunDate)->setTimezone(config('app.timezone'));

            if ($dueAtOutsideWindow) {
                $repeatable->due_at = $nextRunDate;
            }

            $repeatable->cron_expression = $event->expression;
            $repeatable->save();

            $event->before(function () use ($repeatable): void {
                $repeatable->last_run = now();
                $repeatable->save();
            });

            $event->onSuccess(function () use ($repeatable, $nextRunDate): void {
                // Jobs track recurrence/last_success async via the JobProcessed listener
                // in EventServiceProvider, since schedule "success" for a Job means it was
                // dispatched, not completed.
                if ($repeatable->type !== RepeatableTypeEnum::Job) {
                    if ($repeatable->recurrences) {
                        $repeatable->current_recurrence++;
                    }

                    $repeatable->last_success = now();
                }

                $repeatable->due_at = $nextRunDate;
                $repeatable->save();
            });

            $event->onFailure(function () use ($repeatable, $nextRunDate): void {
                $repeatable->due_at = $nextRunDate;
                $repeatable->save();
            });
        }

        // Register repeatables with defaultCron that aren't in the DB
        $scheduledClasses = resolve_static(ScheduleModel::class, 'query')
            ->distinct()
            ->pluck('class')
            ->all();

        Repeatable::all()->each(function (array $repeatable) use ($schedule, $scheduledClasses): void {
            if (in_array($repeatable['class'], $scheduledClasses)) {
                return;
            }

            if (! $repeatable['class']::isRepeatable()) {
                return;
            }

            $defaultCron = $repeatable['class']::defaultCron();

            if (is_null($defaultCron)) {
                return;
            }

            $event = $this->makeScheduleEvent(
                $schedule, $repeatable['type'], $repeatable['class'], $repeatable['parameters']
            );

            if (is_null($event)) {
                return;
            }

            $event->cron($defaultCron->getExpression());
        });

        $dispatcher->dispatch(new ScheduleTasksRegistered($schedule));

        parent::handle($schedule, $dispatcher, $cache, $handler);

        // Run overdue events
        foreach ($overdueEvents as $overdueEvent) {
            if (! $overdueEvent->filtersPass($this->laravel)) {
                $this->dispatcher->dispatch(new ScheduledTaskSkipped($overdueEvent));

                continue;
            }

            if ($overdueEvent->onOneServer) {
                $this->runSingleServerEvent($overdueEvent);
            } else {
                $this->runEvent($overdueEvent);
            }
        }
    }

    protected function makeScheduleEvent(
        Schedule $schedule,
        RepeatableTypeEnum $type,
        string $class,
        ?array $parameters,
        ?int $scheduleId = null
    ): mixed {
        $event = match ($type) {
            RepeatableTypeEnum::Command => $schedule->command($class, $parameters ?? []),
            RepeatableTypeEnum::Job => $schedule->job(tap(
                $parameters ? new $class(...$parameters) : new $class(),
                function ($job) use ($scheduleId): void {
                    if ($scheduleId && in_array(TracksSchedule::class, class_uses_recursive($job))) {
                        $job->scheduleId = $scheduleId;
                    }
                }
            )),
            RepeatableTypeEnum::Invokable => $schedule->call(new $class(), $parameters ?? []),
            RepeatableTypeEnum::Shell => $schedule->exec($class, $parameters ?? []),
            default => null,
        };

        if (is_null($event)) {
            return null;
        }

        $name = $scheduleId ? $class . ':' . $scheduleId : $class;

        // Callback events carry no command, so Laravel would report a failure as "Scheduled command []"
        $event->command ??= $name;

        return $event->name($name);
    }
}
