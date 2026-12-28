<?php

namespace FluxErp\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTime;
use FluxErp\Actions\EmployeeDay\CloseEmployeeDay;
use FluxErp\Contracts\OffersPrinting;
use FluxErp\Enums\AbsenceRequestStateEnum;
use FluxErp\Enums\EmployeeBalanceAdjustmentTypeEnum;
use FluxErp\Enums\SalaryTypeEnum;
use FluxErp\Enums\SalutationEnum;
use FluxErp\Models\Pivots\EmployeeVacationBlackout;
use FluxErp\Models\Pivots\EmployeeWorkTimeModel;
use FluxErp\Traits\Model\Commentable;
use FluxErp\Traits\Model\Communicatable;
use FluxErp\Traits\Model\HasFrontendAttributes;
use FluxErp\Traits\Model\HasTenantAssignment;
use FluxErp\Traits\Model\HasUserModification;
use FluxErp\Traits\Model\HasUuid;
use FluxErp\Traits\Model\InteractsWithMedia;
use FluxErp\Traits\Model\LogsActivity;
use FluxErp\Traits\Model\Printable;
use FluxErp\Traits\Model\SoftDeletes;
use FluxErp\Traits\Scout\Searchable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\File;
use TeamNiftyGmbH\DataTable\Contracts\InteractsWithDataTables;
use Throwable;

class Employee extends FluxModel implements HasMedia, InteractsWithDataTables, OffersPrinting
{
    use Commentable, Communicatable, HasFrontendAttributes, HasTenantAssignment, HasUserModification, HasUuid,
        InteractsWithMedia, LogsActivity, Notifiable, Printable, Searchable, SoftDeletes {
            LogsActivity::getActivitylogOptions as baseGetActivitylogOptions;
        }

    public static string $iconName = 'user';

    protected string $detailRouteName = 'human-resources.employees.id';

    protected $hidden = [
        'base_salary',
        'employer_contribution_rate',
        'hourly_rate',
        'salaryComponents',
    ];

    protected static function booted(): void
    {
        static::saving(function (Employee $employee): void {
            if ($employee->isDirty('lastname') || $employee->isDirty('firstname')) {
                $employee->name = trim($employee->firstname . ' ' . $employee->lastname);
            }

            if ($employee->isDirty('iban') && ! is_null($employee->iban)) {
                $employee->iban = static::normalizeIban($employee->iban);
            }
        });

        static::created(function (Employee $employee): void {
            $employee->syncWorkTimes();
        });

        static::deleted(function (Employee $employee): void {
            if ($employee->isForceDeleting() || ! $employee->user_id) {
                return;
            }

            $employee->user_id = null;
            $employee->saveQuietly();
        });

        static::updated(function (Employee $employee): void {
            if ($employee->wasChanged('user_id')) {
                $employee->syncWorkTimes();
            }
        });
    }

    public static function normalizeIban(string $iban): string
    {
        return str_replace(' ', '', strtoupper($iban));
    }

    protected function casts(): array
    {
        return [
            'salutation' => SalutationEnum::class,
            'date_of_birth' => 'date:Y-m-d',
            'social_security_number' => 'encrypted',
            'tax_identification_number' => 'encrypted',
            'employment_date' => 'date:Y-m-d',
            'termination_date' => 'date:Y-m-d',
            'probation_period_until' => 'date:Y-m-d',
            'fixed_term_contract_until' => 'date:Y-m-d',
            'work_permit_until' => 'date:Y-m-d',
            'residence_permit_until' => 'date:Y-m-d',
            'salary_type' => SalaryTypeEnum::class,
            'health_insurance_member_number' => 'encrypted',
            'iban' => 'encrypted',
            'is_active' => 'boolean',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        $options = $this->baseGetActivitylogOptions();

        return $options->logExcept(array_merge($options->logExceptAttributes, $this->getHidden()));
    }

    // Relations
    public function absenceRequests(): HasMany
    {
        return $this->hasMany(AbsenceRequest::class);
    }

    public function activitiesAsSubject(): MorphMany
    {
        return $this->morphMany(resolve_static(Activity::class, 'class'), 'subject');
    }

    public function employeeBalanceAdjustments(): HasMany
    {
        return $this->hasMany(EmployeeBalanceAdjustment::class);
    }

    public function employeeChangeRequests(): HasMany
    {
        return $this->hasMany(EmployeeChangeRequest::class);
    }

    public function employeeDays(): HasMany
    {
        return $this->hasMany(EmployeeDay::class);
    }

    public function employeeDepartment(): BelongsTo
    {
        return $this->belongsTo(EmployeeDepartment::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function salaryComponents(): HasMany
    {
        return $this->hasMany(SalaryComponent::class);
    }

    public function subordinates(): HasMany
    {
        return $this->hasMany(Employee::class, 'supervisor_id');
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'supervisor_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function vacationBlackouts(): BelongsToMany
    {
        return $this->belongsToMany(VacationBlackout::class, 'employee_vacation_blackout')
            ->using(EmployeeVacationBlackout::class);
    }

    public function vacationCarryOverRule(): BelongsTo
    {
        return $this->belongsTo(VacationCarryoverRule::class, 'vacation_carryover_rule_id');
    }

    public function workTimeModelHistory(): HasMany
    {
        return $this->hasMany(EmployeeWorkTimeModel::class)
            ->orderBy('valid_from', 'desc');
    }

    public function workTimes(): HasMany
    {
        return $this->hasMany(WorkTime::class);
    }

    // Public methods
    public function allowsMediaAccess(): bool
    {
        return $this->user_id === auth()->id()
            || user_can_access_route('human-resources.employees.id');
    }

    public function getAvatarUrl(): ?string
    {
        return $this->getFirstMediaUrl('avatar', 'thumb')
            ?: $this->user?->getAvatarUrl()
                ?: static::icon()->getUrl();
    }

    public function getCurrentOvertimeBalance(bool $includeAdjustments = true): string
    {
        return bcadd(
            $this->employeeDays()
                ->whereDate('date', '<=', now())
                ->sum('plus_minus_overtime_hours'),
            $includeAdjustments
                ? $this->employeeBalanceAdjustments()
                    ->where('type', EmployeeBalanceAdjustmentTypeEnum::Overtime)
                    ->where('effective_date', '<=', now())
                    ->sum('amount')
                : 0
        );
    }

    public function getCurrentVacationDaysBalance(): string
    {
        return $this->getVacationDaysBalance(now());
    }

    public function getDailyWorkHours(Carbon $date): string
    {
        $assignment = $this->getWorkTimeModelAssignment($date);

        return $assignment
            ?->workTimeModel
            ?->getDailyWorkHours($date, $assignment->valid_from) ?? 0;
    }

    public function getDescription(): ?string
    {
        $parts = array_filter([
            $this->job_title,
            $this->email,
            $this->phone,
        ]);

        return implode(', ', $parts) ?: null;
    }

    public function getEmailTemplateModelType(): ?string
    {
        return morph_alias(static::class);
    }

    public function getLabel(): ?string
    {
        return $this->name ?: $this->user?->name;
    }

    public function getMonthlyPersonnelCosts(?Carbon $date = null): array
    {
        $date = ($date ?? now())
            ->copy()
            ->startOfDay();

        $baseSalary = match ($this->salary_type) {
            SalaryTypeEnum::Hourly => bcdiv(
                bcmul(
                    bcmul(
                        $this->hourly_rate ?? 0,
                        $this->workTimeModelHistory
                            ->first(
                                fn (EmployeeWorkTimeModel $assignment): bool => $assignment
                                    ->valid_from
                                    ->lte($date)
                                    && ! $assignment->valid_until?->lt($date)
                            )
                            ?->workTimeModel
                            ?->weekly_hours ?? 0
                    ),
                    52
                ),
                12
            ),
            SalaryTypeEnum::Annual => bcdiv($this->base_salary ?? 0, 12),
            default => bcadd($this->base_salary ?? 0, 0),
        };

        $gross = $this->salaryComponents
            ->filter(
                fn (SalaryComponent $salaryComponent): bool => ! $salaryComponent->valid_from
                    ?->isAfter($date)
                    && ! $salaryComponent->valid_until?->isBefore($date)
            )
            ->reduce(
                fn (string $carry, SalaryComponent $salaryComponent): string => bcadd(
                    $carry,
                    $salaryComponent->getMonthlyAmount()
                ),
                $baseSalary
            );

        $employerContributions = bcdiv(bcmul($gross, $this->employer_contribution_rate ?? 0), 100);

        return [
            'gross' => $gross,
            'employer_contributions' => $employerContributions,
            'total' => bcadd($gross, $employerContributions),
        ];
    }

    public function getTotalVacationDays(
        ?Carbon $start = null,
        ?Carbon $end = null,
        bool $includeAdjustments = true,
        ?Carbon $maxEffectiveDate = null,
    ): string {
        $totalDays = 0;
        $employmentDate = $this->employment_date ?? now();
        $periodStart = max($start, $employmentDate);
        $periodEnd = $end ?? now()->endOfYear();

        if ($this->termination_date) {
            $periodEnd = min($this->termination_date, $periodEnd);
        }

        $assignments = $this->workTimeModelHistory()
            ->with('workTimeModel')
            ->where(function (Builder $query) use ($periodStart, $periodEnd): void {
                $query->where('valid_from', '<=', $periodEnd)
                    ->where(function (Builder $query) use ($periodStart): void {
                        $query->whereNull('valid_until')
                            ->orWhere('valid_until', '>=', $periodStart);
                    });
            })
            ->orderBy('valid_from')
            ->get();

        /** @var EmployeeWorkTimeModel $assignment */
        foreach ($assignments as $assignment) {
            $totalDays = bcadd(
                $totalDays,
                $assignment->getTotalVacationDays(start: $periodStart, end: $periodEnd)
            );
        }

        // Rounded up to the next half day: configured half days stay and no fraction of a day is lost
        $totalDays = bcdiv(bcceil(bcmul(bcround($totalDays, 2), 2)), 2, 1);

        if ($includeAdjustments) {
            $maxEffectiveDate ??= $end;
            $adjustments = $this->employeeBalanceAdjustments()
                ->whereIn(
                    'type',
                    [
                        EmployeeBalanceAdjustmentTypeEnum::Vacation->value,
                        EmployeeBalanceAdjustmentTypeEnum::VacationCarryover->value,
                    ]
                )
                ->when($start, fn (Builder $query) => $query->whereDate('effective_date', '>=', $start))
                ->when(
                    $maxEffectiveDate,
                    fn (Builder $query) => $query->whereDate('effective_date', '<=', $maxEffectiveDate)
                )
                ->sum('amount');
        }

        $totalDays = bcadd($totalDays, $adjustments ?? 0, 2);

        return bcround($totalDays, 2);
    }

    public function getUrl(): ?string
    {
        return $this->detailRoute();
    }

    public function getUsedVacationDays(?Carbon $start = null, ?Carbon $end = null): string
    {
        return $this->getVacationList($start, $end, false)
            ->reduce(fn (?string $carry, $item) => bcadd($carry, $item), 0);
    }

    public function getVacationDaysBalance(Carbon|CarbonInterface $date): string
    {
        return bcsub(
            $this->getTotalVacationDays(
                start: $start = $date->copy()->startOfYear(),
                end: $end = $date->copy()->endOfYear(),
                maxEffectiveDate: $date
            ),
            $this->getUsedVacationDays($start, $end)
        );
    }

    public function getVacationList(?Carbon $start = null, ?Carbon $end = null, bool $calculateHours = true): Collection
    {
        $column = $calculateHours ? 'vacation_hours_used' : 'vacation_days_used';

        $vacationDays = $this->employeeDays()
            ->when(
                $start,
                fn (Builder $query) => $query->whereDate('date', '>=', $start->toDateString())
            )
            ->when(
                $end,
                fn (Builder $query) => $query->whereDate('date', '<=', $end->toDateString())
            )
            ->where($column, '!=', 0)
            ->pluck($column, 'date');

        $this->absenceRequests()
            ->whereRelation('absenceType', 'affects_vacation', true)
            ->where('state', AbsenceRequestStateEnum::Approved)
            ->when(
                $start,
                fn (Builder $query) => $query->whereDate('start_date', '>=', $start)
            )
            ->when(
                $end,
                fn (Builder $query) => $query->whereDate('start_date', '<=', $end)
            )
            ->whereDoesntHave('employeeDays')
            ->get([
                'id',
                'start_date',
                'end_date',
            ])
            ->each(function (AbsenceRequest $absenceRequest) use (&$vacationDays, $column, $end): void {
                $current = $absenceRequest->start_date;
                $periodEnd = min($absenceRequest->end_date, $end ?? $absenceRequest->end_date);

                while ($current->lte($periodEnd)) {
                    $vacationDuration = data_get(
                        resolve_static(
                            CloseEmployeeDay::class,
                            'calculateDayData',
                            [
                                'employee' => $this,
                                'date' => $current,
                            ]
                        ),
                        $column
                    ) ?? 0;

                    if (bccomp($vacationDuration, 0) !== 0
                        && bccomp(
                            $vacationDuration,
                            data_get($vacationDays, $current->toDateString()) ?? 0
                        ) === 1
                    ) {
                        $vacationDays[$current->toDateString()] = $vacationDuration;
                    }

                    $current = $current->addDay();
                }
            });

        return $vacationDays;
    }

    public function getWorkDaysInPeriod(Carbon $startDate, Carbon $endDate): array
    {
        $workDays = [];
        $current = $startDate->copy();

        while ($current->lte($endDate)) {
            if ($this->isWorkDay($current)) {
                $workDays[] = $current;
            }

            $current->addDay();
        }

        return $workDays;
    }

    public function getWorkHoursInPeriod(Carbon $startDate, Carbon $endDate): string|float|int
    {
        $workHours = 0;
        $current = $startDate->copy();

        while ($current->lte($endDate)) {
            if ($this->isWorkDay($current)) {
                $workHours = bcadd($workHours, $this->getDailyWorkHours($current));
            }

            $current->addDay();
        }

        return $workHours;
    }

    public function getWorkedDates(Carbon $start, Carbon $end): array
    {
        $timezone = config('flux.display_timezone') ?? config('app.timezone');
        $from = Carbon::parse($start->toDateString(), $timezone)->setTimezone(config('app.timezone'));
        $until = Carbon::parse($end->toDateString(), $timezone)
            ->addDay()
            ->setTimezone(config('app.timezone'));

        return $this->workTimes()
            ->where('is_daily_work_time', true)
            ->where('is_pause', false)
            ->where('total_time_ms', '>', 0)
            ->where('started_at', '>=', $from)
            ->where('started_at', '<', $until)
            ->pluck('started_at')
            ->map(fn (CarbonInterface $startedAt) => $startedAt->copy()->setTimezone($timezone)->toDateString())
            ->unique()
            ->values()
            ->all();
    }

    public function getWorkTimeModel(?Carbon $date = null): ?WorkTimeModel
    {
        return $this->getWorkTimeModelAssignment($date)?->workTimeModel;
    }

    public function getWorkTimeModelAssignment(?Carbon $date = null): ?EmployeeWorkTimeModel
    {
        return $date
            ? $this->workTimeModelHistory()
                ->orderBy('valid_from', 'desc')
                ->where('valid_from', '<=', $date)
                ->with('workTimeModel')
                ->first()
            : $this->workTimeModelHistory()
                ->whereNull('valid_until')
                ->with('workTimeModel')
                ->first();
    }

    public function isDocumentOwnedBy(?Authenticatable $user): bool
    {
        return $user instanceof User && $this->user_id === $user->getKey();
    }

    public function isEmployed(CarbonInterface $date): bool
    {
        return (! $this->employment_date || $this->employment_date->lte($date))
            && (! $this->termination_date || $this->termination_date->gte($date));
    }

    public function isWorkDay(Carbon $date, bool $forAbsences = false): bool
    {
        $assignment = $this->getWorkTimeModelAssignment($date);

        if (! $assignment?->workTimeModel) {
            return false;
        }

        // Only full-day holidays make it a non-work day
        // Half-day holidays still require work for the other half
        $holiday = resolve_static(Holiday::class, 'query')
            ->isHoliday($date, $this->location_id)
            ->first();

        if ($holiday && ! $holiday->is_half_day) {
            return false;
        }

        if ($forAbsences && $assignment->workTimeModel->has_flexible_work_days) {
            return true;
        }

        if ($forAbsences && ! $assignment->workTimeModel->has_fixed_hours) {
            return $assignment->workTimeModel->work_days_per_week
                && $date->dayOfWeekIso <= $assignment->workTimeModel->work_days_per_week;
        }

        return bccomp($assignment->workTimeModel->getDailyWorkHours($date, $assignment->valid_from), 0) === 1;
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('avatar')
            ->acceptsFile(function (File $file) {
                return str_starts_with($file->mimeType, 'image/');
            })
            ->useDisk('public')
            ->singleFile();

        $this->addMediaCollection('documents')
            ->acceptsFile(function (File $file) {
                return in_array($file->mimeType, [
                    'application/pdf',
                    'application/msword',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'image/jpeg',
                    'image/png',
                ]);
            })
            ->useDisk('local');
    }

    public function storesMediaPrivately(): bool
    {
        return true;
    }

    public function syncWorkTimes(): void
    {
        $workTimes = resolve_static(WorkTime::class, 'query')
            ->withTrashed()
            ->where(fn (Builder $query) => $query
                ->where('employee_id', $this->getKey())
                ->whereNotNull('user_id')
                ->where('user_id', '!=', $this->user_id ?? 0)
            )
            ->when($this->user_id, fn (Builder $query) => $query
                ->orWhere(fn (Builder $query) => $query
                    ->where('user_id', $this->user_id)
                    ->where(fn (Builder $query) => $query
                        ->whereNull('employee_id')
                        ->orWhere('employee_id', '!=', $this->getKey())
                    )
                )
            );

        $days = $workTimes->clone()
            ->where('is_daily_work_time', true)
            ->where('is_locked', true)
            ->get(['id', 'employee_id', 'user_id', 'started_at', 'is_pause', 'parent_id'])
            ->flatMap(fn (WorkTime $workTime) => [
                [$workTime->employee_id, $date = $workTime->employeeDayDate($workTime->started_at)],
                [
                    $this->user_id && $workTime->user_id == $this->user_id ? $this->getKey() : null,
                    $date,
                ],
            ])
            ->filter(fn (array $day) => $day[0])
            ->unique(fn (array $day) => implode('|', $day));

        $workTimes->update([
            'employee_id' => $this->user_id
                ? DB::raw('CASE WHEN user_id = ' . (int) $this->user_id . ' THEN ' . $this->getKey() . ' END')
                : null,
        ]);

        foreach ($days as [$employeeId, $date]) {
            try {
                CloseEmployeeDay::make([
                    'employee_id' => $employeeId,
                    'date' => $date,
                ])
                    ->validate()
                    ->execute();
            } catch (Throwable) {
            }
        }
    }

    // Scopes
    protected function scopeEmployed(Builder $query, DateTime $untilDate): void
    {
        $date = $untilDate->format('Y-m-d');
        $query->whereHas('workTimeModelHistory')
            ->where('is_active', true)
            ->whereRaw(
                'COALESCE(employment_date, 0) <= ? '
                . 'AND COALESCE(termination_date, \'9999-12-31\') >= ?',
                [
                    $date,
                    $date,
                ]
            );
    }
}
