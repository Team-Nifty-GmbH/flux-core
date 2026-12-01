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
        $paymentRun = resolve_static(PaymentRun::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        $isFirstExport = is_null($paymentRun->exported_at);
        // The file carries exported_at, so it is fixed on the first export and every later download is identical.
        $paymentRun->exported_at ??= now()->startOfSecond();

        try {
            $xml = ForeignTransferPain001::make($paymentRun);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['id' => [$e->getMessage()]])
                ->errorBag('exportForeignTransferFile');
        }

        if ($isFirstExport) {
            $paymentRun->save();

            if ($paymentRun->state instanceof Open) {
                UpdatePaymentRun::make([
                    'id' => $paymentRun->getKey(),
                    'state' => Pending::$name,
                ])
                    ->validate()
                    ->execute();
            }
        }

        return $xml;
    }
}
