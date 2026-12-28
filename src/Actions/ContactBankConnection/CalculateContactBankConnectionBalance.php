<?php

namespace FluxErp\Actions\ContactBankConnection;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Rulesets\ContactBankConnection\CalculateContactBankConnectionBalanceRuleset;

class CalculateContactBankConnectionBalance extends FluxAction
{
    public static function models(): array
    {
        return [ContactBankConnection::class];
    }

    protected function getRulesets(): string|array
    {
        return CalculateContactBankConnectionBalanceRuleset::class;
    }

    public function performAction(): ContactBankConnection
    {
        $contactBankConnection = resolve_static(ContactBankConnection::class, 'query')
            ->whereKey($this->getData('id'))
            ->lockForUpdate()
            ->first();

        // A locking read sees bookings committed after this transaction started.
        $contactBankConnection->balance = $contactBankConnection->transactions()
            ->sharedLock()
            ->sum('amount');
        $contactBankConnection->save();

        return $contactBankConnection->withoutRelations()->fresh();
    }
}
