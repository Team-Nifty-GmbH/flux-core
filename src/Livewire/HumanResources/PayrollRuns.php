<?php

namespace FluxErp\Livewire\HumanResources;

use FluxErp\Livewire\DataTables\PayrollRunList;
use FluxErp\Livewire\Forms\PayrollRunForm;
use FluxErp\Models\Tenant;
use FluxErp\Support\Livewire\Attributes\DataTableForm;
use FluxErp\Traits\Livewire\DataTable\DataTableHasFormEdit;
use Illuminate\View\ComponentAttributeBag;
use Livewire\Attributes\Renderless;

class PayrollRuns extends PayrollRunList
{
    use DataTableHasFormEdit {
        DataTableHasFormEdit::save as traitSave;
        DataTableHasFormEdit::edit as traitEdit;
    }

    protected static string $detailRouteName = 'human-resources.payroll-runs.show';

    #[DataTableForm]
    public PayrollRunForm $payrollRunForm;

    protected ?string $includeBefore = 'flux::livewire.human-resources.payroll-runs';

    #[Renderless]
    public function edit(string|int|null $id = null): void
    {
        if ($id) {
            $this->redirectRoute(
                name: static::$detailRouteName,
                parameters: ['id' => $id],
                navigate: true
            );

            return;
        }

        $this->traitEdit();
        $this->payrollRunForm->tenant_id = resolve_static(Tenant::class, 'default')?->getKey();
        $this->payrollRunForm->period = now()
            ->startOfMonth()
            ->toDateString();
    }

    #[Renderless]
    public function save(): bool
    {
        $result = $this->traitSave();

        if ($result) {
            $this->redirectRoute(
                name: static::$detailRouteName,
                parameters: ['id' => $this->payrollRunForm->id],
                navigate: true
            );
        }

        return $result;
    }

    protected function getRowAttributes(): ComponentAttributeBag
    {
        return new ComponentAttributeBag([
            'x-on:click' => '$wire.edit(record.id)',
            'class' => 'cursor-pointer',
        ]);
    }

    protected function getViewData(): array
    {
        return array_merge(
            parent::getViewData(),
            [
                'tenants' => resolve_static(Tenant::class, 'query')
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->toArray(),
            ]
        );
    }
}
