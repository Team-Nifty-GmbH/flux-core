<?php

namespace FluxErp\Actions\Employee;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\Employee;
use FluxErp\Models\EmployeeDepartment;
use FluxErp\Rulesets\Employee\UpdateEmployeeRuleset;
use FluxErp\Traits\Action\ValidatesEmployeeUserLink;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class UpdateEmployee extends FluxAction
{
    use ValidatesEmployeeUserLink;

    public static function models(): array
    {
        return [Employee::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateEmployeeRuleset::class;
    }

    public function performAction(): Employee
    {
        $employee = resolve_static(Employee::class, 'query')
            ->whereKey($this->getData('id'))
            ->firstOrFail();

        $employee->fill($this->getData());
        $employee->save();

        return $employee->withoutRelations()->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $employee = resolve_static(Employee::class, 'query')
            ->whereKey($this->getData('id'))
            ->first([
                'id',
                'employee_department_id',
                'location_id',
                'tenant_id',
                'user_id',
                'employment_date',
                'termination_date',
                'probation_period_until',
                'fixed_term_contract_until',
            ]);

        $tenantId = (int) ($this->getData('tenant_id') ?? $employee->tenant_id);
        $userId = array_key_exists('user_id', $this->getData()) ? $this->getData('user_id') : $employee->user_id;

        if (
            $userId
            && ($userId !== $employee->user_id || $tenantId !== $employee->tenant_id)
        ) {
            $this->validateUserLink($tenantId, 'updateEmployee', $userId);
        }

        $errors = [];
        $employmentDate = array_key_exists('employment_date', $this->getData())
            ? $this->getData('employment_date')
            : $employee->employment_date;
        foreach ([
            'termination_date' => 'The termination date must be after the employment date.',
            'probation_period_until' => 'The probation period end must be after the employment date.',
            'fixed_term_contract_until' => 'The fixed term contract end must be after the employment date.',
        ] as $field => $message) {
            $date = array_key_exists($field, $this->getData())
                ? $this->getData($field)
                : $employee->{$field};

            if (
                $employmentDate
                && $date
                && Carbon::parse($date)->lte(Carbon::parse($employmentDate))
            ) {
                $errors[$field] = [__($message)];
            }
        }

        if (
            $this->getData('employee_department_id')
            && ($locationId = $this->getData('location_id') ?? $employee->location_id)
            && resolve_static(EmployeeDepartment::class, 'query')
                ->whereKey($this->getData('employee_department_id'))
                ->where('location_id', $locationId)
                ->doesntExist()
        ) {
            $errors['employee_department_id'] = [
                __('The selected department is not available for the selected location.'),
            ];
        } elseif (
            $this->getData('location_id')
            && $employee->employee_department_id
            && resolve_static(EmployeeDepartment::class, 'query')
                ->whereKey($employee->employee_department_id)
                ->where('location_id', $this->getData('location_id'))
                ->doesntExist()
        ) {
            $errors['location_id'] = [__('The selected location is not available for the given department.')];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors)
                ->errorBag('updateEmployee');
        }
    }
}
