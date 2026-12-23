<?php

namespace FluxErp\Models;

use FluxErp\Contracts\ExcludedFromSearch;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollRunLine extends FluxModel implements ExcludedFromSearch
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'is_base_salary' => 'boolean',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class);
    }

    public function salaryComponent(): BelongsTo
    {
        return $this->belongsTo(SalaryComponent::class);
    }

    public function wageType(): BelongsTo
    {
        return $this->belongsTo(WageType::class)->withTrashed();
    }
}
