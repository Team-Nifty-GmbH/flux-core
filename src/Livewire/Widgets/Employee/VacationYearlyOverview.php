<?php

namespace FluxErp\Livewire\Widgets\Employee;

use Carbon\Carbon;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\DayPartEnum;
use FluxErp\Enums\EmployeeBalanceAdjustmentTypeEnum;
use FluxErp\Livewire\Employee\Dashboard;
use FluxErp\Models\AbsenceRequest;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeBalanceAdjustment;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Traits\Livewire\Widget\Widgetable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Number;
use Livewire\Attributes\Locked;
use Livewire\Component;

class VacationYearlyOverview extends Component
{
    use Widgetable;

    #[Locked]
    public ?int $employeeId = null;

    public array $yearlyData = [];

    public static function getCategory(): ?string
    {
        return 'Employees';
    }

    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public static function getDefaultHeight(): int
    {
        return 2;
    }

    public static function getDefaultOrderColumn(): int
    {
        return 0;
    }

    public static function getDefaultOrderRow(): int
    {
        return 2;
    }

    public static function getDefaultWidth(): int
    {
        return 6;
    }

    public function mount(): void
    {
        $this->calculateYearlyData();
    }

    public function render(): View
    {
        return view('flux::livewire.widgets.employee.vacation-yearly-overview');
    }

    public function calculateYearlyData(): void
    {
        /** @var Employee $employee */
        $employee = resolve_static(Employee::class, 'query')
            ->whereKey($this->employeeId)
            ->first();

        if (! $employee->employment_date) {
            return;
        }

        $currentYear = now()->year;
        if ($employee->termination_date) {
            $currentYear = min($currentYear, $employee->termination_date->year);
        }

        $startYear = $employee->employment_date->year;
        $endYear = $employee->termination_date ? $employee->termination_date->year : null;

        $this->yearlyData = [];

        $data = [];
        for ($year = $startYear; $year <= $currentYear; $year++) {
            $yearStart = Carbon::create($year);
            $yearEnd = Carbon::create($year, 12, 31);

            $carryoverDays = $employee->employeeBalanceAdjustments()
                ->where('type', EmployeeBalanceAdjustmentTypeEnum::VacationCarryover)
                ->whereYear('effective_date', $year)
                ->where(function (Builder $query) use ($yearStart): void {
                    // An overdrawn balance is carried over as a negative amount at the start of the year
                    $query->where('amount', '>', 0)
                        ->orWhereDate('effective_date', $yearStart);
                })
                ->sum('amount');

            $expiredCarryoverDays = $employee->employeeBalanceAdjustments()
                ->where('type', EmployeeBalanceAdjustmentTypeEnum::VacationCarryover)
                ->whereYear('effective_date', $year)
                ->whereDate('effective_date', '>', $yearStart)
                ->where('amount', '<', 0)
                ->sum('amount');

            // Use days methods directly
            $earnedDays = $employee->getTotalVacationDays($yearStart, $yearEnd, false);

            // Use the new getUsedVacationDays method (what was actually deducted)
            $usedDays = $employee->getUsedVacationDays($yearStart, $yearEnd);

            // Get requested vacation days (approved absence requests)
            $requestedDays = resolve_static(AbsenceRequest::class, 'query')
                ->where('employee_id', $employee->getKey())
                ->where('state', AbsenceRequestStateEnum::Approved)
                ->where(function (Builder $query) use ($yearStart, $yearEnd): void {
                    $query->whereBetween('start_date', [$yearStart, $yearEnd])
                        ->orWhereBetween('end_date', [$yearStart, $yearEnd]);
                })
                ->whereHas('absenceType', function ($query): void {
                    $query->where('affects_vacation', true);
                })
                ->get()
                ->sum(function (AbsenceRequest $absenceRequest) use ($employee, $yearStart, $yearEnd) {
                    $absenceRequest->setRelation('employee', $employee);
                    $start = max($absenceRequest->start_date, $yearStart);
                    $end = min($absenceRequest->end_date, $yearEnd);

                    return $absenceRequest->getAffectedWorkDays($start, $end)->count()
                        * match ($absenceRequest->day_part?->value) {
                            DayPartEnum::FullDay => 1,
                            DayPartEnum::FirstHalf, DayPartEnum::SecondHalf => 0.5,
                            default => 0,
                        };
                });

            $adjustmentsDays = $employee->employeeBalanceAdjustments()
                ->where('type', EmployeeBalanceAdjustmentTypeEnum::Vacation)
                ->whereYear('effective_date', $year)
                ->sum('amount');

            $availableDays = bcadd(
                bcadd(bcadd($carryoverDays, $expiredCarryoverDays), $earnedDays),
                $adjustmentsDays
            );
            $remainingDays = bcsub($availableDays, $usedDays);

            $data[] = [
                'year' => $year,
                'carryover_days' => Number::format($carryoverDays, 1),
                'expired_carryover_days' => Number::format($expiredCarryoverDays, 1),
                'earned_days' => Number::format($earnedDays, 1),
                'adjustments_days' => Number::format($adjustmentsDays, 1),
                'available_days' => Number::format($availableDays, 1),
                'requested_days' => Number::format($requestedDays, 1),
                'used_days' => Number::format($usedDays, 1),
                'remaining_days' => Number::format($remainingDays, 2),
                'is_current' => $year === $currentYear,
                'is_first_year' => $employmentYear = $year === $startYear,
                'is_last_year' => $terminationYear = $endYear && $year === $endYear,
                'employment_date' => $employmentYear
                    ? $employee->employment_date
                        ->locale(app()->getLocale())
                        ->isoFormat('L')
                    : null,
                'termination_date' => $terminationYear
                    ? $employee->termination_date
                        ->locale(app()->getLocale())
                        ->isoFormat('L')
                    : null,
            ];
        }

        $this->yearlyData = array_reverse($data);
    }

    protected function liveUpdateMethod(): string
    {
        return 'calculateYearlyData';
    }

    protected function liveUpdates(): array
    {
        return [
            $this->modelChannel(AbsenceRequest::class) => [
                AbsenceRequest::class => ['created', 'updated', 'deleted'],
            ],
            $this->modelChannel(EmployeeBalanceAdjustment::class) => [
                EmployeeBalanceAdjustment::class => ['created', 'updated', 'deleted'],
            ],
            $this->modelChannel(EmployeeWorkTimeModel::class) => [
                EmployeeWorkTimeModel::class => ['created', 'updated', 'deleted'],
            ],
        ];
    }
}
