<?php

namespace FluxErp\Console\Commands\HumanResources;

use FluxErp\Models\WorkTime;
use FluxErp\Models\WorkTimeSurchargeType;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\table;

class BackfillWorkTimeSurcharges extends Command
{
    protected $description = 'Calculate the surcharges of locked work times that have none yet, '
        . 'for the current or the previous month.';

    protected $signature = 'flux:backfill-work-time-surcharges
        {month : The month to calculate, e.g. 2027-01}
        {--force : Store the surcharges instead of only showing them}';

    public function handle(): int
    {
        $timezone = config('flux.display_timezone') ?? config('app.timezone');
        $currentMonth = now($timezone)->startOfMonth();
        $month = collect([$currentMonth, $currentMonth->copy()->subMonth()])
            ->first(fn (Carbon $month): bool => $month->format('Y-m') === $this->argument('month'));

        if (! $month) {
            error('Only the current and the previous month can be calculated, older months count as settled.');

            return self::FAILURE;
        }

        $workTimeCount = 0;
        $minutes = [];

        resolve_static(WorkTime::class, 'query')
            ->whereNotNull('employee_id')
            ->where('started_at', '>=', $month->copy()->setTimezone(config('app.timezone')))
            ->where('started_at', '<', $month->copy()->addMonth()->setTimezone(config('app.timezone')))
            ->whereNotNull('ended_at')
            ->where('is_daily_work_time', true)
            ->where('is_locked', true)
            ->where('is_pause', false)
            ->whereDoesntHave('workTimeSurcharges')
            ->lazyById()
            ->each(function (WorkTime $workTime) use (&$workTimeCount, &$minutes): void {
                $surcharges = $workTime->getSurcharges();

                if (! $surcharges) {
                    return;
                }

                $workTimeCount++;

                foreach ($surcharges as $surcharge) {
                    $typeId = data_get($surcharge, 'work_time_surcharge_type_id');
                    $minutes[$typeId] = ($minutes[$typeId] ?? 0) + data_get($surcharge, 'minutes');

                    if ($this->option('force')) {
                        $workTime->workTimeSurcharges()->create($surcharge);
                    }
                }
            });

        if ($minutes) {
            table(
                ['Surcharge type', 'Percentage', 'Minutes'],
                resolve_static(WorkTimeSurchargeType::class, 'query')
                    ->whereKey(array_keys($minutes))
                    ->get(['id', 'name', 'percentage'])
                    ->map(fn (WorkTimeSurchargeType $type): array => [
                        $type->name,
                        $type->percentage,
                        $minutes[$type->getKey()],
                    ])
                    ->all()
            );
        }

        info(
            ($this->option('force')
                ? 'Work times calculated: '
                : 'Preview, run again with --force to store. Work times to calculate: ')
            . $workTimeCount
        );

        return self::SUCCESS;
    }
}
