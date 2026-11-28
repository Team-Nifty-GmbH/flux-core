<?php

namespace FluxErp\Actions\EmployeeChangeRequest;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Models\User;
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

        $authId = auth()->id();
        collect([
            $changeRequest->employee?->supervisor?->user,
            $changeRequest->employee?->employeeDepartment?->manager?->user,
        ])
            ->first(fn (?User $user): bool => $user?->is_active && $user->getKey() !== $authId)
            ?->notify(EmployeeChangeRequestCreatedNotification::make($changeRequest));

        return $changeRequest->refresh();
    }
}
