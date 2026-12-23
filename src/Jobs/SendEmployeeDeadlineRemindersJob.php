<?php

namespace FluxErp\Jobs;

use Cron\CronExpression;
use FluxErp\Actions\Employee\UpdateEmployee;
use FluxErp\Console\Scheduling\Repeatable;
use FluxErp\Models\Employee;
use FluxErp\Models\User;
use FluxErp\Notifications\Employee\EmployeeDeadlineNotification;
use FluxErp\Traits\Job\TracksSchedule;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

class SendEmployeeDeadlineRemindersJob implements Repeatable, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, TracksSchedule;

    public const int DAYS_BEFORE = 30;

    public const array FIELDS = [
        'probation_period_until',
        'fixed_term_contract_until',
        'work_permit_until',
        'residence_permit_until',
    ];

    public static function defaultCron(): ?CronExpression
    {
        return new CronExpression('0 6 * * *');
    }

    public static function description(): ?string
    {
        return 'Remind supervisors of employee deadlines such as the end of the probation period.';
    }

    public static function isRepeatable(): bool
    {
        return true;
    }

    public static function name(): string
    {
        return class_basename(static::class);
    }

    public static function parameters(): array
    {
        return [];
    }

    public static function withoutOverlapping(): bool
    {
        return true;
    }

    public function handle(): void
    {
        $hrUsers = $this->usersAllowedToUpdateEmployees();
        $today = now()->toDateString();
        $until = now()
            ->addDays(static::DAYS_BEFORE)
            ->toDateString();

        foreach (static::FIELDS as $field) {
            resolve_static(Employee::class, 'query')
                ->where('is_active', true)
                ->whereBetween($field, [$today, $until])
                ->where(
                    fn (Builder $query) => $query->whereNull('termination_date')
                        ->orWhereColumn('termination_date', '>=', $field)
                )
                ->with(['supervisor.user', 'employeeDepartment.manager.user'])
                ->each(function (Employee $employee) use ($field, $hrUsers): void {
                    $recipient = collect([
                        $employee->supervisor?->user,
                        $employee->employeeDepartment?->manager?->user,
                    ])
                        ->first(fn (?User $user): bool => $user?->is_active
                            && $user->canAccessTenant($employee->tenant_id)
                        );

                    $recipients = $recipient
                        ? collect([$recipient])
                        : $hrUsers->filter(
                            fn (User $user): bool => $user->canAccessTenant($employee->tenant_id)
                        );

                    if ($recipients->isEmpty()) {
                        return;
                    }

                    DB::transaction(function () use ($employee, $field, $recipients): void {
                        $isNew = DB::table('employee_deadline_reminders')
                            ->insertOrIgnore([
                                'employee_id' => $employee->getKey(),
                                'field' => $field,
                                'deadline' => $employee->{$field}->toDateString(),
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);

                        if ($isNew) {
                            Notification::send(
                                $recipients,
                                EmployeeDeadlineNotification::make(
                                    $employee->withoutRelations(),
                                    $field
                                )
                            );
                        }
                    });
                });
        }
    }

    protected function usersAllowedToUpdateEmployees(): Collection
    {
        try {
            return resolve_static(User::class, 'query')
                ->permission('action.' . UpdateEmployee::name())
                ->where('is_active', true)
                ->get();
        } catch (PermissionDoesNotExist) {
            return collect();
        }
    }
}
