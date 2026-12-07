<?php

namespace FluxErp\Livewire\Widgets\HumanResources;

use FluxErp\Enums\ChartColorEnum;
use FluxErp\Livewire\HumanResources\Dashboard;
use FluxErp\Livewire\Support\Widgets\Charts\BarChart;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDepartment;
use FluxErp\Models\SalaryComponent;
use FluxErp\Support\Auth\PermissionSet;
use FluxErp\Traits\Livewire\Widget\MoneyChartFormattingTrait;
use FluxErp\Traits\Livewire\Widget\Widgetable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Js;

class PersonnelCostsByDepartmentChart extends BarChart
{
    use MoneyChartFormattingTrait, Widgetable;

    public ?array $plotOptions = [
        'bar' => [
            'horizontal' => true,
            'endingShape' => 'rounded',
            'columnWidth' => '75%',
        ],
    ];

    public static function getCategory(): ?string
    {
        return 'Human Resources';
    }

    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public function calculateChart(): void
    {
        abort_unless(PermissionSet::make()->allows('widget.' . $this->getName()), 403);

        $departments = resolve_static(Employee::class, 'query')
            ->employed(now())
            ->with([
                'employeeDepartment:id,name',
                'salaryComponents:id,employee_id,amount,payment_interval,valid_from,valid_until',
                'workTimeModelHistory.workTimeModel:id,weekly_hours',
            ])
            ->get([
                'id',
                'employee_department_id',
                'salary_type',
                'base_salary',
                'hourly_rate',
                'employer_contribution_rate',
            ])
            ->groupBy('employeeDepartment.id')
            ->map(fn (Collection $employees): array => [
                'name' => $employees->first()->employeeDepartment?->name ?? __('No Department'),
                'total' => (float) $employees->reduce(
                    fn (string $carry, Employee $employee): string => bcadd(
                        $carry,
                        $employee->getMonthlyPersonnelCosts()['total']
                    ),
                    '0'
                ),
            ])
            ->sortByDesc('total');

        if ($departments->isEmpty()) {
            $this->series = [];
            $this->xaxis = null;

            return;
        }

        $this->xaxis = [
            'categories' => $departments
                ->pluck('name')
                ->toArray(),
        ];

        $this->series = [
            [
                'name' => __('Personnel Costs'),
                'data' => $departments
                    ->pluck('total')
                    ->map(fn (float $total): float => round($total, 2))
                    ->toArray(),
                'color' => ChartColorEnum::Blue,
            ],
        ];
    }

    #[Js]
    public function xAxisFormatter(): string
    {
        return $this->moneyFormatterJs();
    }

    #[Js]
    public function yAxisFormatter(): string
    {
        return <<<'JS'
            return val;
        JS;
    }

    protected function liveUpdates(): array
    {
        return [
            $this->modelChannel(Employee::class) => [
                Employee::class => ['created', 'updated', 'deleted'],
            ],
            $this->modelChannel(EmployeeDepartment::class) => [
                EmployeeDepartment::class => ['updated', 'deleted'],
            ],
            $this->modelChannel(SalaryComponent::class) => [
                SalaryComponent::class => ['created', 'updated', 'deleted'],
            ],
        ];
    }
}
