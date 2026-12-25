<?php

namespace FluxErp\Livewire\Employee;

use FluxErp\Actions\EmployeeChangeRequest\ApproveEmployeeChangeRequest;
use FluxErp\Actions\EmployeeChangeRequest\RejectEmployeeChangeRequest;
use FluxErp\Livewire\DataTables\EmployeeChangeRequestList;
use FluxErp\Models\Country;
use FluxErp\Models\EmployeeChangeRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Modelable;
use Livewire\Attributes\Renderless;
use Spatie\Permission\Exceptions\UnauthorizedException;
use TeamNiftyGmbH\DataTable\Htmlables\DataTableButton;

class ChangeRequests extends EmployeeChangeRequestList
{
    #[Locked]
    public array $changeRequest = [];

    public ?string $comment = null;

    #[Locked, Modelable]
    public ?int $employeeId = null;

    protected ?string $includeBefore = 'flux::livewire.employee.change-requests';

    protected function getRowActions(): array
    {
        return [
            DataTableButton::make()
                ->text(__('View'))
                ->icon('eye')
                ->color('indigo')
                ->attributes([
                    'x-on:click' => '$wire.show(record.id)',
                ]),
        ];
    }

    #[Renderless]
    public function approve(): bool
    {
        return $this->decide(ApproveEmployeeChangeRequest::class);
    }

    #[Renderless]
    public function reject(): bool
    {
        return $this->decide(RejectEmployeeChangeRequest::class);
    }

    #[Renderless]
    public function resetChangeRequest(): void
    {
        $this->reset('changeRequest', 'comment');
    }

    #[Renderless]
    public function show(int $id): void
    {
        if (! resolve_static(ApproveEmployeeChangeRequest::class, 'canPerformAction', [false])
            && ! resolve_static(RejectEmployeeChangeRequest::class, 'canPerformAction', [false])
        ) {
            exception_to_notifications(
                UnauthorizedException::forPermissions(['action.' . ApproveEmployeeChangeRequest::name()]),
                $this
            );

            return;
        }

        $changeRequest = resolve_static(EmployeeChangeRequest::class, 'query')
            ->whereKey($id)
            ->where('employee_id', $this->employeeId)
            ->firstOrFail();

        $this->changeRequest = [
            'id' => $changeRequest->getKey(),
            'state' => $changeRequest->state->value,
            'changes' => collect($changeRequest->data)
                ->map(fn (mixed $value, string $attribute): array => [
                    'label' => $this->attributeLabel($attribute),
                    'current' => $this->displayValue(
                        $attribute,
                        data_get($changeRequest->previous_data, $attribute)
                    ),
                    'proposed' => $this->displayValue($attribute, $value),
                ])
                ->values()
                ->all(),
        ];
        $this->comment = $changeRequest->comment;

        $this->modalOpen('employee-change-request-decision-modal');
    }

    protected function decide(string $action): bool
    {
        try {
            $action::make([
                'id' => data_get($this->changeRequest, 'id'),
                'comment' => $this->comment,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->modalClose('employee-change-request-decision-modal');
        $this->resetChangeRequest();
        $this->loadData();

        return true;
    }

    protected function displayValue(string $attribute, mixed $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        return match ($attribute) {
            'country_id' => resolve_static(Country::class, 'query')
                ->whereKey($value)
                ->value('name'),
            'salutation' => __(Str::headline($value)),
            default => (string) $value,
        };
    }

    protected function getBuilder(Builder $builder): Builder
    {
        return $builder->where('employee_id', $this->employeeId);
    }
}
