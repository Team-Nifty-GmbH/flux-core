<?php

namespace FluxErp\Livewire\PayrollRun;

use FluxErp\Actions\PayrollRun\CalculatePayrollRun;
use FluxErp\Actions\PayrollRun\ClosePayrollRun;
use FluxErp\Actions\PayrollRun\ExportPayrollRun;
use FluxErp\Actions\PayrollRun\ReopenPayrollRun;
use FluxErp\Livewire\Forms\PayrollRunForm;
use FluxErp\Models\Media;
use FluxErp\Models\PayrollRun as PayrollRunModel;
use FluxErp\Models\PayrollRunAbsence;
use FluxErp\Models\Tenant;
use FluxErp\Support\Payroll\PayrollTargetManager;
use FluxErp\Traits\Livewire\Actions;
use FluxErp\Traits\Livewire\SupportsFileDownloads;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Spatie\Permission\Exceptions\UnauthorizedException;

class PayrollRun extends Component
{
    use Actions, SupportsFileDownloads;

    #[Locked]
    public array $absences = [];

    #[Locked]
    public array $exports = [];

    public PayrollRunForm $payrollRunForm;

    public ?string $payrollTarget = null;

    public function mount(PayrollRunModel $id): void
    {
        $this->fillFromModel($id);
        $this->payrollTarget = array_key_first(app(PayrollTargetManager::class)->all());
    }

    public function render(): View
    {
        return view(
            'flux::livewire.human-resources.payroll-run',
            [
                'payrollTargets' => collect(app(PayrollTargetManager::class)->all())
                    ->map(fn (string $class, string $name): array => [
                        'value' => $name,
                        'label' => resolve_static($class, 'label'),
                    ])
                    ->values()
                    ->toArray(),
                'tenantName' => resolve_static(Tenant::class, 'query')
                    ->whereKey($this->payrollRunForm->tenant_id)
                    ->value('name'),
            ]
        );
    }

    public function close(): bool
    {
        try {
            ClosePayrollRun::make(['id' => $this->payrollRunForm->id])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->refreshForm();
        $this->dispatch('dataTableReload');
        $this->toast()
            ->success(__(':model closed', ['model' => __('Payroll Run')]))
            ->send();

        return true;
    }

    #[Renderless]
    public function delete(): void
    {
        try {
            $this->payrollRunForm->delete();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return;
        }

        $this->redirectRoute(name: 'human-resources.payroll-runs', navigate: true);
    }

    public function export(): bool
    {
        try {
            $media = ExportPayrollRun::make([
                'id' => $this->payrollRunForm->id,
                'payroll_target' => $this->payrollTarget,
            ])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->refreshForm();

        if ($media->count() === 1) {
            $this->download($media->first());

            return true;
        }

        $this->toast()
            ->success(__(':count files exported', ['count' => $media->count()]))
            ->send();

        return true;
    }

    public function recalculate(): bool
    {
        try {
            CalculatePayrollRun::make(['id' => $this->payrollRunForm->id])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->dispatch('dataTableReload');
        $this->toast()
            ->success(__(':model recalculated', ['model' => __('Payroll Run')]))
            ->send();

        return true;
    }

    public function reopen(): bool
    {
        try {
            ReopenPayrollRun::make(['id' => $this->payrollRunForm->id])
                ->checkPermission()
                ->validate()
                ->execute();
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return false;
        }

        $this->refreshForm();
        $this->dispatch('dataTableReload');
        $this->toast()
            ->success(__(':model reopened', ['model' => __('Payroll Run')]))
            ->send();

        return true;
    }

    protected function fillFromModel(PayrollRunModel $payrollRun): void
    {
        $this->payrollRunForm->fill($payrollRun);
        $this->absences = $payrollRun->absences()
            ->with(['absenceType:id,name', 'employee:id,user_id,name', 'employee.user:id,name'])
            ->orderBy('date_from')
            ->get()
            ->map(fn (PayrollRunAbsence $absence): array => [
                'id' => $absence->getKey(),
                'employee' => $absence->employee?->getLabel(),
                'absence_type' => $absence->absenceType?->name,
                'date_from' => $absence->date_from->toDateString(),
                'date_to' => $absence->date_to->toDateString(),
                'days' => $absence->days,
                'hours' => $absence->hours,
            ])
            ->toArray();
        $this->exports = $payrollRun->getMedia('exports')
            ->sortByDesc('id')
            ->map(fn (Media $media): array => [
                'id' => $media->getKey(),
                'file_name' => $media->file_name,
                'created_at' => $media->created_at?->toDateTimeString(),
            ])
            ->values()
            ->toArray();
    }

    protected function refreshForm(): void
    {
        $this->fillFromModel(
            resolve_static(PayrollRunModel::class, 'query')
                ->whereKey($this->payrollRunForm->id)
                ->firstOrFail()
        );
    }
}
