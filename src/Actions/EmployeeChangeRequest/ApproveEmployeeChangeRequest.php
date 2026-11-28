<?php

namespace FluxErp\Actions\EmployeeChangeRequest;

use FluxErp\Actions\Employee\UpdateEmployee;
use FluxErp\Actions\FluxAction;
use FluxErp\Enums\EmployeeChangeRequestStateEnum;
use FluxErp\Models\EmployeeChangeRequest;
use FluxErp\Models\User;
use FluxErp\Rulesets\EmployeeChangeRequest\DecideEmployeeChangeRequestRuleset;
use Illuminate\Support\Facades\DB;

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
            ->firstOrFail();

        return DB::transaction(function () use ($changeRequest): EmployeeChangeRequest {
            UpdateEmployee::make(array_merge(
                $changeRequest->data,
                ['id' => $changeRequest->employee_id]
            ))
                ->validate()
                ->execute();

            $user = auth()->user();
            $changeRequest->fill([
                'state' => EmployeeChangeRequestStateEnum::Approved,
                'comment' => $this->getData('comment'),
                'decided_by_id' => $user instanceof User ? $user->getKey() : null,
                'decided_at' => now(),
            ]);
            $changeRequest->save();

            return $changeRequest->withoutRelations()->fresh();
        });
    }
}
