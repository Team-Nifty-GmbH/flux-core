<?php

namespace FluxErp\Livewire\Employee;

use Carbon\Carbon;
use FluxErp\Models\WorkTimeSurcharge;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Number;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Modelable;
use Livewire\Component;

class WorkTimeSurcharges extends Component
{
    #[Locked, Modelable]
    public ?int $employeeId = null;

    public ?string $month = null;

    public function mount(): void
    {
        $this->month ??= now(config('flux.display_timezone') ?? config('app.timezone'))->format('Y-m');
    }

    public function render(): View
    {
        return view('flux::livewire.employee.work-time-surcharges');
    }

    #[Computed]
    public function summary(): array
    {
        $month = rescue(
            fn () => Carbon::createFromFormat('!Y-m', $this->month),
            now(config('flux.display_timezone') ?? config('app.timezone'))->startOfMonth(),
            false
        );

        return resolve_static(WorkTimeSurcharge::class, 'query')
            ->where('employee_id', $this->employeeId)
            ->whereBetween('date', [
                $month->toDateString(),
                $month->copy()
                    ->endOfMonth()
                    ->toDateString(),
            ])
            ->join(
                'work_time_surcharge_types',
                'work_time_surcharge_types.id',
                '=',
                'work_time_surcharges.work_time_surcharge_type_id'
            )
            ->groupBy(
                'work_time_surcharges.work_time_surcharge_type_id',
                'work_time_surcharge_types.name',
                'work_time_surcharge_types.code',
                'work_time_surcharges.percentage',
                'work_time_surcharges.is_tax_free'
            )
            ->orderBy('work_time_surcharge_types.name')
            ->selectRaw(
                'work_time_surcharge_types.name, work_time_surcharge_types.code, work_time_surcharges.percentage,'
                . ' work_time_surcharges.is_tax_free, SUM(work_time_surcharges.minutes) AS minutes'
            )
            ->toBase()
            ->get()
            ->map(fn (object $row) => [
                'name' => $row->name,
                'code' => $row->code,
                'percentage' => Number::format($row->percentage, maxPrecision: 2) . ' %',
                'is_tax_free' => $row->is_tax_free ? __('Yes') : __('No'),
                'hours' => bcdiv($row->minutes, 60, 2),
            ])
            ->all();
    }
}
