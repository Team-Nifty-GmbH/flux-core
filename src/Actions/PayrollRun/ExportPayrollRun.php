<?php

namespace FluxErp\Actions\PayrollRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Actions\Media\UploadMedia;
use FluxErp\Enums\PayrollRunStateEnum;
use FluxErp\Models\Media;
use FluxErp\Models\PayrollRun;
use FluxErp\Rulesets\PayrollRun\ExportPayrollRunRuleset;
use FluxErp\Support\Payroll\PayrollTargetManager;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Throwable;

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
            ->lockForUpdate()
            ->firstOrFail();

        if ($payrollRun->state !== PayrollRunStateEnum::Closed) {
            throw ValidationException::withMessages([
                'id' => ['Close the payroll run before exporting it.'],
            ])
                ->errorBag('exportPayrollRun');
        }

        try {
            $files = app(PayrollTargetManager::class)
                ->get($this->getData('payroll_target'))
                ->export($payrollRun);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages([
                'payroll_target' => ['The payroll run could not be exported.'],
            ])
                ->errorBag('exportPayrollRun');
        }

        $media = collect($files)
            ->map(function (string $contents, string $fileName) use ($payrollRun): Media {
                $stream = fopen('php://temp', 'r+');
                fwrite($stream, $contents);
                rewind($stream);

                return UploadMedia::make([
                    'model_type' => $payrollRun->getMorphClass(),
                    'model_id' => $payrollRun->getKey(),
                    'collection_name' => 'exports',
                    'media' => $stream,
                    'media_type' => 'stream',
                    'name' => $fileName,
                    'file_name' => $fileName,
                ])
                    ->force()
                    ->validate()
                    ->execute();
            })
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
                'id' => ['Close the payroll run before exporting it.'],
            ])
                ->errorBag('exportPayrollRun');
        }
    }
}
