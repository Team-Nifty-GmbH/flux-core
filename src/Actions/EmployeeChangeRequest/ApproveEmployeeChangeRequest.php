<?php

namespace FluxErp\Actions\EmployeeChangeRequest;

use FluxErp\Actions\Employee\UpdateEmployee;
use FluxErp\Actions\FluxAction;
use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Models\User;
use FluxErp\Notifications\Employee\EmployeeChangeRequestApprovedNotification;
use FluxErp\Rulesets\EmployeeChangeRequest\DecideEmployeeChangeRequestRuleset;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class ApproveEmployeeChangeRequest extends FluxAction
{
    public static function models(): array
    {
        return [EmployeeChangeRequest::class];
    }

    protected function getRulesets(): string|array
    {
        return DecideEmployeeChangeRequestRuleset::class;
    }

    public function performAction(): EmployeeChangeRequest
    {
        $changeRequest = resolve_static(EmployeeChangeRequest::class, 'query')
            ->whereKey($this->getData('id'))
            ->where('state', EmployeeChangeRequestStateEnum::Pending)
            ->lockForUpdate()
            ->first();
        $employee = resolve_static(Employee::class, 'query')
            ->whereKey($changeRequest?->employee_id)
            ->lockForUpdate()
            ->first();
        $user = auth()->user();
        $userId = $user instanceof User ? $user->getKey() : null;

        if (! $changeRequest || ! $employee) {
            throw ValidationException::withMessages([
                'id' => [__('The change request is no longer pending.')],
            ])
                ->errorBag('approveEmployeeChangeRequest');
        }

        if ($employee->user_id && $employee->user_id === $userId) {
            throw ValidationException::withMessages([
                'id' => [__('You can not decide on a change request for your own employee.')],
            ])
                ->errorBag('approveEmployeeChangeRequest');
        }

        $data = Arr::only(
            $changeRequest->data,
            resolve_static(EmployeeChangeRequest::class, 'class')::CHANGEABLE_ATTRIBUTES
        );
        $changed = collect(resolve_static(
            EmployeeChangeRequest::class,
            'currentValues',
            ['employee' => $employee, 'attributes' => array_keys($data)]
        ))
            ->contains(
                fn (?string $value, string $attribute): bool => $value !== data_get(
                    $changeRequest->previous_data,
                    $attribute
                )
            );

        if ($changed) {
            throw ValidationException::withMessages([
                'id' => [__('The personal data changed since the request was filed, please file a new request.')],
            ])
                ->errorBag('approveEmployeeChangeRequest');
        }

        UpdateEmployee::make(array_merge(
            $data,
            ['id' => $employee->getKey()]
        ))
            ->checkPermission()
            ->validate()
            ->execute();

        $changeRequest->fill([
            'state' => EmployeeChangeRequestStateEnum::Approved,
            'comment' => $this->getData('comment'),
            'decided_by_id' => $userId,
            'decided_at' => now(),
        ]);
        $changeRequest->save();

        $employee->user?->notify(
            EmployeeChangeRequestApprovedNotification::make($changeRequest->withoutRelations())
        );

        return $changeRequest->withoutRelations()
            ->fresh();
    }
}
