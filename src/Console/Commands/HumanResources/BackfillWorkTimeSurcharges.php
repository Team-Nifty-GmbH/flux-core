<?php

namespace FluxErp\Console\Commands\HumanResources;

use FluxErp\Models\WorkTime;
use FluxErp\Models\WorkTimeSurcharge;
use FluxErp\Models\WorkTimeSurchargeType;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\table;
use function Laravel\Prompts\warning;

class BackfillWorkTimeSurcharges extends Command
{
    protected $description = 'Calculate the missing surcharges of locked work times, '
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
        $kept = [];
        $minutes = [];

        resolve_static(WorkTime::class, 'query')
            ->whereNotNull('employee_id')
            ->where('started_at', '>=', $month->copy()->setTimezone(config('app.timezone')))
            ->where('started_at', '<', $month->copy()->addMonth()->setTimezone(config('app.timezone')))
            ->whereNotNull('ended_at')
            ->where('is_daily_work_time', true)
            ->where('is_locked', true)
            ->where('is_pause', false)
            ->select(['id', 'employee_id', 'started_at'])
            ->with('employee:id,name')
            ->lazyById()
            ->each(function (WorkTime $workTime) use ($timezone, &$workTimeCount, &$kept, &$minutes): void {
                [$surcharges, $hasKept] = DB::transaction(fn (): array => $this->backfill($workTime->getKey()));

                $workTimeCount += $surcharges ? 1 : 0;

                if ($hasKept) {
                    $kept[] = [
                        $workTime->getKey(),
                        $workTime->employee?->name,
                        $workTime->started_at->copy()->setTimezone($timezone)->toDateString(),
                    ];
                }

                foreach ($surcharges as $surcharge) {
                    $typeId = data_get($surcharge, 'work_time_surcharge_type_id');
                    $minutes[$typeId] = ($minutes[$typeId] ?? 0) + data_get($surcharge, 'minutes');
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

        if ($kept) {
            warning(
                'Work times left with their stored surcharges, although a new type would replace or shorten them: '
                . count($kept)
            );
            table(['Work time', 'Employee', 'Date'], $kept);
        }

        return self::SUCCESS;
    }

    protected function backfill(int $workTimeId): array
    {
        $workTime = resolve_static(WorkTime::class, 'query')
            ->whereKey($workTimeId)
            ->when($this->option('force'), fn (Builder $query) => $query->lockForUpdate())
            ->first();

        if (! $workTime) {
            return [[], false];
        }

        $stored = $workTime->workTimeSurcharges()
            ->with(['workTimeSurchargeType' => fn (BelongsTo $query) => $query->withTrashed()])
            ->get();
        $storedGroups = $stored
            ->map(fn (WorkTimeSurcharge $surcharge): ?string => $surcharge->workTimeSurchargeType?->group())
            ->all();
        $groups = resolve_static(WorkTimeSurchargeType::class, 'query')
            ->get()
            ->mapWithKeys(fn (WorkTimeSurchargeType $type): array => [$type->getKey() => $type->group()]);

        [$kept, $surcharges] = collect($workTime->getSurcharges())
            ->reject(fn (array $surcharge): bool => $stored->contains(
                'work_time_surcharge_type_id',
                data_get($surcharge, 'work_time_surcharge_type_id')
            ))
            ->partition(fn (array $surcharge): bool => in_array(
                $groups->get(data_get($surcharge, 'work_time_surcharge_type_id')),
                $storedGroups
            ));

        if ($this->option('force')) {
            $workTime->workTimeSurcharges()->createMany($surcharges);
        }

        return [$surcharges->all(), $kept->isNotEmpty()];
    }
}
