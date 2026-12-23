<?php

namespace FluxErp\States\Order\PaymentState;

use FluxErp\States\EndableState;
use Spatie\ModelStates\StateConfig;
use TeamNiftyGmbH\DataTable\Contracts\HasFrontendFormatter;

abstract class PaymentState extends EndableState implements HasFrontendFormatter
{
    abstract public function color(): string;

    public static function config(): StateConfig
    {
        return data_get(static::$config, static::class) ?? parent::config()
            ->default(Open::class)
            ->allowTransitions([
                [
                    [
                        Open::class,
                        PartialPaid::class,
                        Overpaid::class,
                        InOpenPaymentRun::class,
                        InPayment::class,
                    ],
                    Paid::class,
                ],
                [
                    [
                        Paid::class,
                        PartialPaid::class,
                        Overpaid::class,
                        InOpenPaymentRun::class,
                        InPayment::class,
                    ],
                    Open::class,
                ],
                [
                    [
                        Paid::class,
                        Open::class,
                        Overpaid::class,
                        InOpenPaymentRun::class,
                        InPayment::class,
                    ],
                    PartialPaid::class,
                ],
                [
                    [
                        Paid::class,
                        Open::class,
                        PartialPaid::class,
                        InOpenPaymentRun::class,
                        InPayment::class,
                    ],
                    Overpaid::class,
                ],
                [
                    [
                        Open::class,
                        PartialPaid::class,
                        Overpaid::class,
                    ],
                    InOpenPaymentRun::class,
                ],
                [
                    InOpenPaymentRun::class,
                    InPayment::class,
                ],
            ]);
    }

    public static function getFrontendFormatter(...$args): string|array
    {
        return [
            'state',
            self::getStateMapping()
                ->map(fn ($key) => (new $key(''))->color()),
        ];
    }
}
