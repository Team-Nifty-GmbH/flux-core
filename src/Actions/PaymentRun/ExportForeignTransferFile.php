<?php

namespace FluxErp\Actions\PaymentRun;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\PaymentRun;
use FluxErp\Rulesets\PaymentRun\ExportForeignTransferFileRuleset;
use FluxErp\States\PaymentRun\Open;
use FluxErp\States\PaymentRun\Pending;
use FluxErp\Support\Banking\ForeignTransferPain001;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ExportForeignTransferFile extends FluxAction
{
    public static function models(): array
    {
        return [PaymentRun::class];
    }

    protected function getRulesets(): string|array
    {
        return ExportForeignTransferFileRuleset::class;
    }

    public function performAction(): string
    {
        // the lock keeps two concurrent first exports from building two different files
        $paymentRun = resolve_static(PaymentRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->lockForUpdate()
            ->first();

        // the file is stored on the first export, every later download returns exactly that file
        if ($paymentRun->export_file) {
            return $paymentRun->export_file;
        }

        if (! $paymentRun->state instanceof Open) {
            throw ValidationException::withMessages([
                'state' => [__('Only an open payment run can be exported.')],
            ])
                ->errorBag('exportForeignTransferFile');
        }

        $paymentRun->exported_at ??= now()->startOfSecond();

        try {
            $xml = ForeignTransferPain001::make($paymentRun);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['id' => [$e->getMessage()]])
                ->errorBag('exportForeignTransferFile');
        }

        $paymentRun->export_file = $xml;
        $paymentRun->save();

        if ($paymentRun->state instanceof Open) {
            UpdatePaymentRun::make([
                'id' => $paymentRun->getKey(),
                'state' => Pending::$name,
            ])
                ->validate()
                ->execute();
        }

        return $xml;
    }
}
