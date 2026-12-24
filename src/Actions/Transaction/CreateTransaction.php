<?php

namespace FluxErp\Actions\Transaction;

use FluxErp\Actions\ContactBankConnection\CalculateContactBankConnectionBalance;
use FluxErp\Actions\FluxAction;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Transaction;
use FluxErp\Rulesets\Transaction\CreateTransactionRuleset;
use Illuminate\Support\Str;

class CreateTransaction extends FluxAction
{
    public static function models(): array
    {
        return [Transaction::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateTransactionRuleset::class;
    }

    public function performAction(): Transaction
    {
        if (! is_null($this->getData('contact_bank_connection_id'))) {
            // Bookings on one credit account run one after another, so the balance sees all of them.
            resolve_static(ContactBankConnection::class, 'query')
                ->whereKey($this->getData('contact_bank_connection_id'))
                ->lockForUpdate()
                ->first(['id']);
        }

        $transaction = app(Transaction::class, ['attributes' => $this->data]);
        $transaction->save();

        if (! is_null($transaction->contact_bank_connection_id)) {
            CalculateContactBankConnectionBalance::make([
                'id' => $transaction->contact_bank_connection_id,
            ])
                ->validate()
                ->execute();
        }

        return $transaction->fresh();
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->getData('counterpart_iban'))) {
            $this->data['counterpart_iban'] = Str::of($this->getData('counterpart_iban'))
                ->upper()
                ->remove(' ')
                ->toString();
        }

        if (is_string($this->getData('counterpart_bic'))) {
            $this->data['counterpart_bic'] = Str::of($this->getData('counterpart_bic'))
                ->upper()
                ->remove(' ')
                ->toString();
        }
    }
}
