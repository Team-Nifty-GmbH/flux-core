<?php

namespace FluxErp\Console\Commands\HumanResources;

use FluxErp\Actions\EmployeeDay\CloseEmployeeDay;
use FluxErp\Models\EmployeeDay;
use FluxErp\Models\WorkTime;
use Illuminate\Console\Command;
use Throwable;

class RecloseEmployeeDaysInDisplayTimezone extends Command
{
    protected $signature = 'flux:reclose-employee-days-in-display-timezone';

    protected $description = 'Close the employee days again whose locked work times start on another date '
        . 'in the display timezone than in the app timezone';

    public function handle(): int
    {
        $days = [];

        resolve_static(WorkTime::class, 'query')
            ->whereNotNull('employee_id')
            ->where('is_daily_work_time', true)
            ->where('is_locked', true)
            ->with('parent:id,started_at')
            ->select(['id', 'employee_id', 'started_at', 'is_pause', 'parent_id'])
            ->lazyById()
            ->each(function (WorkTime $workTime) use (&$days): void {
                // The day the work time counted for before (its start in the app timezone)
                // and the day it counts for now (display timezone, a pause on the day of its work time)
                $previousDate = $workTime->started_at->copy()
                    ->setTimezone(config('app.timezone'))
                    ->toDateString();
                $date = $workTime->employeeDayDate($workTime->started_at);

                if ($previousDate === $date) {
                    return;
                }

                // Only a previous day that was closed holds hours of this work time
                if (resolve_static(EmployeeDay::class, 'query')
                    ->where('employee_id', $workTime->employee_id)
                    ->where('date', $previousDate)
                    ->exists()
                ) {
                    $days[$workTime->employee_id . '|' . $previousDate] = [$workTime->employee_id, $previousDate];
                }

                $days[$workTime->employee_id . '|' . $date] = [$workTime->employee_id, $date];
            });

        foreach ($days as [$employeeId, $date]) {
            try {
                CloseEmployeeDay::make([
                    'employee_id' => $employeeId,
                    'date' => $date,
                ])
                    ->validate()
                    ->execute();
            } catch (Throwable $e) {
                report($e);
            }
        }

        $this->info(count($days) . ' employee days closed again.');

        return self::SUCCESS;
    }
}
