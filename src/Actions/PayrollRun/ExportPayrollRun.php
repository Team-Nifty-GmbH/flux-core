<?php

namespace FluxErp\Actions\PayrollRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Models\PayrollRun;
use FluxErp\Rulesets\PayrollRun\ExportPayrollRunRuleset;
use FluxErp\Support\Payroll\PayrollTargetManager;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ExportPayrollRun extends FluxAction
{
    public static function models(): array
    {
        return [PayrollRun::class];
    }

    protected function getRulesets(): string|array
    {
        return ExportPayrollRunRuleset::class;
    }

    public function performAction(): Collection
    {
        /** @var PayrollRun $payrollRun */
        $payrollRun = resolve_static(PayrollRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->with([
                'absences.absenceType',
                'absences.employee',
                'lines.employee',
                'lines.wageType',
                'tenant',
            ])
            ->firstOrFail();

        $files = app(PayrollTargetManager::class)
            ->get($this->getData('payroll_target'))
            ->export($payrollRun);

        $media = collect($files)
            ->map(fn (string $contents, string $fileName) => UploadMedia::make([
                'model_type' => $payrollRun->getMorphClass(),
                'model_id' => $payrollRun->getKey(),
                'collection_name' => 'exports',
                'media' => $contents,
                'media_type' => 'string',
                'name' => $fileName,
                'file_name' => $fileName,
            ])
                ->force()
                ->validate()
                ->execute()
            )
            ->values();

        $payrollRun->fill([
            'payroll_target' => $this->getData('payroll_target'),
            'exported_at' => now(),
        ]);
        $payrollRun->save();

        return $media;
    }

    protected function validateData(): void
    {
        parent::validateData();

        if (resolve_static(PayrollRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->where('state', PayrollRunStateEnum::Open)
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'id' => [__('Close the payroll run before exporting it.')],
            ])
                ->errorBag('exportPayrollRun');
        }
    }
}
