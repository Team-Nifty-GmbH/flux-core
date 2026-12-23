<?php

namespace FluxErp\Actions\EmployeeChangeRequest;

use FluxErp\Actions\Employee\UpdateEmployee;
use FluxErp\Actions\FluxAction;
use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Models\Permission;
use FluxErp\Models\User;
use FluxErp\Notifications\Employee\EmployeeChangeRequestCreatedNotification;
use FluxErp\Rulesets\EmployeeChangeRequest\CreateEmployeeChangeRequestRuleset;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

class CreateEmployeeChangeRequest extends FluxAction
{
    public static function models(): array
    {
        return [EmployeeChangeRequest::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateEmployeeChangeRequestRuleset::class;
    }

    public function performAction(): EmployeeChangeRequest
    {
        $employee = resolve_static(Employee::class, 'query')
            ->whereKey($this->getData('employee_id'))
            ->firstOrFail();
        $user = auth()->user();
        $authId = $user instanceof User ? $user->getKey() : null;

        if (! $employee->user_id || $employee->user_id !== $authId) {
            throw ValidationException::withMessages([
                'employee_id' => [__('A change request can only be filed for your own employee.')],
            ])
                ->errorBag('createEmployeeChangeRequest');
        }

        $changeRequest = app(EmployeeChangeRequest::class, [
            'attributes' => [
                'employee_id' => $employee->getKey(),
                'data' => $this->getData('data'),
                'previous_data' => resolve_static(
                    EmployeeChangeRequest::class,
                    'currentValues',
                    [
                        'employee' => $employee,
                        'attributes' => array_keys($this->getData('data')),
                    ]
                ),
                'state' => EmployeeChangeRequestStateEnum::Pending,
            ],
        ]);
        $changeRequest->save();

        $approver = collect([
            $employee->supervisor?->user,
            $employee->employeeDepartment?->manager?->user,
        ])
            ->first(
                fn (?User $user): bool => $user?->is_active
                    && $user->getKey() !== $authId
                    && $this->canApprove($user, $employee)
            );

        Notification::send(
            $approver ? [$approver] : $this->usersAllowedToApprove($employee, $authId),
            EmployeeChangeRequestCreatedNotification::make($changeRequest)
        );

        return $changeRequest->refresh();
    }

    protected function canApprove(User $user, Employee $employee): bool
    {
        return $user->canAccessTenant($employee->tenant_id)
            && collect([ApproveEmployeeChangeRequest::name(), UpdateEmployee::name()])
                ->every(
                    fn (string $action): bool => $user->can('action.' . $action)
                        || resolve_static(Permission::class, 'query')
                            ->where('name', 'action.' . $action)
                            ->doesntExist()
                );
    }

    protected function usersAllowedToApprove(Employee $employee, ?int $exceptUserId): Collection
    {
        try {
            return resolve_static(User::class, 'query')
                ->permission('action.' . ApproveEmployeeChangeRequest::name())
                ->where('is_active', true)
                ->whereKeyNot($exceptUserId)
                ->get()
                ->filter(fn (User $user): bool => $this->canApprove($user, $employee))
                ->values();
        } catch (PermissionDoesNotExist) {
            return collect();
        }
    }
}
