<?php

namespace FluxErp\Enums;

use FluxErp\Enums\Traits\EnumTrait;

enum PaymentRunTypeEnum: string
{
    use EnumTrait;
    case DirectDebit = 'direct_debit';

    case ForeignTransfer = 'foreign_transfer';

    case MoneyTransfer = 'money_transfer';
}
