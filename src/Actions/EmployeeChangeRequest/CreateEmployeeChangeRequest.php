<?php

namespace FluxErp\Actions\EmployeeChangeRequest;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Notifications\Employee\EmployeeChangeRequestCreatedNotification;
use FluxErp\Rulesets\EmployeeChangeRequest\CreateEmployeeChangeRequestRuleset;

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
        $changeRequest = app(EmployeeChangeRequest::class, [
            'attributes' => array_merge(
                $this->getData(),
                ['state' => EmployeeChangeRequestStateEnum::Pending]
            ),
        ]);
        $changeRequest->save();

        $employee = $changeRequest->employee;
        $approver = $employee->supervisor?->user ?? $employee->employeeDepartment?->manager?->user;

        if ($approver && $approver->getKey() !== auth()->id()) {
            $approver->notify(EmployeeChangeRequestCreatedNotification::make($changeRequest));
        }

        return $changeRequest->refresh();
    }
}
