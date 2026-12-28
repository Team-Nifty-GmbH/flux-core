<?php

namespace FluxErp\Console\Commands\HumanResources;

use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Models\Employee;
use FluxErp\Models\PayrollRun;
use FluxErp\Models\WorkTime;
use FluxErp\Models\WorkTimeSurcharge;
use FluxErp\Models\WorkTimeSurchargeType;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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
            ->first(
                fn (Carbon $month): bool => $month->format('Y-m') === $this->argument('month')
            );

        if (is_null($month)) {
            error(
                'Only the current and the previous month can be calculated, '
                . 'older months count as settled.'
            );

            return self::FAILURE;
        }

        $closedPayrollRuns = resolve_static(PayrollRun::class, 'query')
            ->where('period', $month->toDateString())
            ->where('state', PayrollRunStateEnum::Closed)
            ->with('tenant:id,name')
            ->get(['id', 'tenant_id']);

        if ($closedPayrollRuns->isNotEmpty()) {
            warning(
                'Left out, the payroll run of the month is closed: '
                . $closedPayrollRuns
                    ->map(
                        fn (PayrollRun $payrollRun): string => $payrollRun->tenant?->name
                            ?? $payrollRun->tenant_id
                    )
                    ->implode(', ')
            );
        }

        $groups = resolve_static(WorkTimeSurchargeType::class, 'query')
            ->get(['id', 'surcharge_type_enum'])
            ->mapWithKeys(fn (WorkTimeSurchargeType $type): array => [$type->getKey() => $type->group()]);
        $workTimeCount = 0;
        $kept = [];
        $minutes = [];

        resolve_static(WorkTime::class, 'query')
            ->whereNotNull('employee_id')
            ->whereNotIn(
                'employee_id',
                resolve_static(Employee::class, 'query')
                    ->withTrashed()
                    ->whereIntegerInRaw('tenant_id', $closedPayrollRuns->pluck('tenant_id'))
                    ->select('id')
            )
            ->where('started_at', '>=', $month->copy()->setTimezone(config('app.timezone')))
            ->where('started_at', '<', $month->copy()->addMonth()->setTimezone(config('app.timezone')))
            ->whereNotNull('ended_at')
            ->where('is_daily_work_time', true)
            ->where('is_locked', true)
            ->where('is_pause', false)
            ->select(['id', 'employee_id', 'started_at'])
            ->with('employee:id,name')
            ->lazyById()
            ->each(function (WorkTime $workTime) use (
                $groups,
                $timezone,
                &$workTimeCount,
                &$kept,
                &$minutes
            ): void {
                [$surcharges, $hasKept] = DB::transaction(
                    fn (): array => $this->backfill($workTime->getKey(), $groups)
                );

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

        if (! $minutes && ! $kept) {
            info('Nothing to calculate.');

            return self::SUCCESS;
        }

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
                'Work times with a stored surcharge of the same group, the new type was not added: '
                . count($kept)
            );
            table(['Work time', 'Employee', 'Date'], $kept);
        }

        return self::SUCCESS;
    }

    protected function backfill(int $workTimeId, Collection $groups): array
    {
        $workTime = resolve_static(WorkTime::class, 'query')
            ->whereKey($workTimeId)
            ->when($this->option('force'), fn (Builder $query) => $query->lockForUpdate())
            ->first();

        if (! $workTime) {
            return [[], false];
        }

        $stored = $workTime->workTimeSurcharges()
            ->with('workTimeSurchargeType')
            ->get();
        $storedGroups = $stored
            ->map(fn (WorkTimeSurcharge $surcharge): ?string => $surcharge->workTimeSurchargeType?->group())
            ->all();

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
