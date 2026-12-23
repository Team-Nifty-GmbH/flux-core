<?php

namespace FluxErp\Actions\EmployeeChangeRequest;

use FluxErp\Actions\FluxAction;
use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Models\User;
use FluxErp\Notifications\Employee\EmployeeChangeRequestRejectedNotification;
use FluxErp\Rulesets\EmployeeChangeRequest\DecideEmployeeChangeRequestRuleset;
use Illuminate\Validation\ValidationException;

class RejectEmployeeChangeRequest extends FluxAction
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
            ->with('employee.user')
            ->lockForUpdate()
            ->first();
        $user = auth()->user();
        $userId = $user instanceof User ? $user->getKey() : null;

        if (! $changeRequest?->employee) {
            throw ValidationException::withMessages([
                'id' => [__('The change request is no longer pending.')],
            ])
                ->errorBag('rejectEmployeeChangeRequest');
        }

        if (
            $changeRequest->employee->user_id
            && $changeRequest->employee->user_id === $userId
        ) {
            throw ValidationException::withMessages([
                'id' => [__('You can not decide on a change request for your own employee.')],
            ])
                ->errorBag('rejectEmployeeChangeRequest');
        }

        $changeRequest->fill([
            'state' => EmployeeChangeRequestStateEnum::Rejected,
            'comment' => $this->getData('comment'),
            'decided_by_id' => $userId,
            'decided_at' => now(),
        ]);
        $changeRequest->save();

        $changeRequest->employee->user?->notify(
            EmployeeChangeRequestRejectedNotification::make($changeRequest->withoutRelations())
        );

        return $changeRequest->withoutRelations()
            ->fresh();
    }
}
