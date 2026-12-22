<?php

namespace FluxErp\Models\Pivots;

use Carbon\Carbon;
use FluxErp\Models\Employee;
use FluxErp\Models\WorkTimeModel;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeWorkTimeModel extends FluxPivot
{
    use HasUserModification, SoftDeletes;

    public $timestamps = true;

    protected $table = 'employee_work_time_model';

    protected function casts(): array
    {
        return [
            'valid_from' => 'date',
            'valid_until' => 'date',
        ];
    }

    // Relations
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function workTimeModel(): BelongsTo
    {
        return $this->belongsTo(WorkTimeModel::class)
            ->withTrashed();
    }

    // Public methods
    public function getTotalVacationDays(?Carbon $start = null, ?Carbon $end = null): string
    {
        $annualVacationDays = $this->annual_vacation_days ?? $this->workTimeModel->annual_vacation_days ?? 0;

        $end = ($end ?? $this->valid_until ?? now()->endOfYear())->copy()->startOfDay();
        $start = ($start ?? $this->valid_from)->copy()->startOfDay();

        if ($this->valid_from->isAfter($start)) {
            $start = $this->valid_from->copy()->startOfDay();
        }

        if ($this->valid_until && $this->valid_until->isBefore($end)) {
            $end = $this->valid_until->copy()->startOfDay();
        }

        if ($end->isBefore($start)) {
            return 0;
        }

        // Unrounded, the caller rounds once after adding up all assignments
        return bcmul($start->diffInYears($end->addDay()), $annualVacationDays);
    }
}
