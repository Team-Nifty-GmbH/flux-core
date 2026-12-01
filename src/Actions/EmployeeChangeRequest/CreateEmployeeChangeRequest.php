<?php

namespace FluxErp\Actions\EmployeeChangeRequest;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Models\User;
use FluxErp\Notifications\Employee\EmployeeChangeRequestCreatedNotification;
use FluxErp\Rulesets\EmployeeChangeRequest\CreateEmployeeChangeRequestRuleset;
use Illuminate\Validation\ValidationException;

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
                    ['employee' => $employee, 'attributes' => array_keys($this->getData('data'))]
                ),
                'state' => EmployeeChangeRequestStateEnum::Pending,
            ],
        ]);
        $changeRequest->save();

        collect([
            $employee->supervisor?->user,
            $employee->employeeDepartment?->manager?->user,
        ])
            ->first(fn (?User $user): bool => $user?->is_active && $user->getKey() !== $authId)
            ?->notify(EmployeeChangeRequestCreatedNotification::make($changeRequest));

        return $changeRequest->refresh();
    }
}
