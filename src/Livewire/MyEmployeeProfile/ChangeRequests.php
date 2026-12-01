<?php

namespace FluxErp\Livewire\MyEmployeeProfile;

use FluxErp\Actions\EmployeeChangeRequest\CreateEmployeeChangeRequest;
use FluxErp\Livewire\DataTables\EmployeeChangeRequestList;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeChangeRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Renderless;
use Spatie\Permission\Exceptions\UnauthorizedException;
use TeamNiftyGmbH\DataTable\Htmlables\DataTableButton;

class ChangeRequests extends EmployeeChangeRequestList
{
    public array $proposal = [];

    protected ?string $includeBefore = 'flux::livewire.my-employee-profile.change-requests';

    protected function getTableActions(): array
    {
        return [
            DataTableButton::make()
                ->text(__('Request change'))
                ->icon('pencil')
                ->color('indigo')
                ->attributes([
                    'x-on:click' => '$wire.edit()',
                ]),
        ];
    }

    #[Renderless]
    public function edit(): void
    {
        $this->proposal = resolve_static(
            EmployeeChangeRequest::class,
            'currentValues',
            [
                'employee' => $this->ownEmployee(),
                'attributes' => $this->changeableAttributes(),
            ]
        );

        $this->modalOpen('employee-change-request-modal');
    }

    #[Renderless]
    public function save(): bool
    {
        $employee = $this->ownEmployee();
        $current = resolve_static(
            EmployeeChangeRequest::class,
            'currentValues',
            [
                'employee' => $employee,
                'attributes' => $this->changeableAttributes(),
            ]
        );

        $changes = collect($this->changeableAttributes())
            ->mapWithKeys(fn (string $attribute): array => [
                $attribute => resolve_static(
                    EmployeeChangeRequest::class,
                    'normalizeValue',
                    [
                        'attribute' => $attribute,
                        'value' => data_get($this->proposal, $attribute),
                    ]
                ),
            ])
            ->filter(
                fn (?string $value, string $attribute): bool => $value !== $current[$attribute]
            )
            ->all();

        if (! $changes) {
            $this->toast()
                ->warning(__('Nothing changed'))
                ->send();

            return false;
        }

        try {
            CreateEmployeeChangeRequest::make([
                'employee_id' => $employee->getKey(),
                'data' => $changes,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->toast()
            ->success(__('Change request submitted'))
            ->send();

        $this->loadData();

        return true;
    }

    protected function changeableAttributes(): array
    {
        return resolve_static(EmployeeChangeRequest::class, 'class')::CHANGEABLE_ATTRIBUTES;
    }

    protected function getBuilder(Builder $builder): Builder
    {
        return $builder->where('employee_id', auth()->user()?->employee?->getKey());
    }

    protected function ownEmployee(): Employee
    {
        return resolve_static(Employee::class, 'query')
            ->whereKey(auth()->user()?->employee?->getKey())
            ->firstOrFail();
    }
}
