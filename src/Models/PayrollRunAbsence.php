<?php

namespace FluxErp\Models;

use FluxErp\Contracts\ExcludedFromSearch;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollRunAbsence extends FluxModel implements ExcludedFromSearch
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'date_from' => 'date:Y-m-d',
            'date_to' => 'date:Y-m-d',
        ];
    }

    public function absenceRequest(): BelongsTo
    {
        return $this->belongsTo(AbsenceRequest::class)->withTrashed();
    }

    public function absenceType(): BelongsTo
    {
        return $this->belongsTo(AbsenceType::class)->withTrashed();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    public function payrollRun(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class);
    }
}
