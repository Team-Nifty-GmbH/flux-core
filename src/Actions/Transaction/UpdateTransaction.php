<?php

namespace FluxErp\Actions\Transaction;

use FluxErp\Actions\ContactBankConnection\CalculateContactBankConnectionBalance;
use FluxErp\Actions\FluxAction;
use FluxErp\Models\Transaction;
use FluxErp\Rulesets\Transaction\UpdateTransactionRuleset;
use FluxErp\Traits\Action\LocksCreditAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UpdateTransaction extends FluxAction
{
    use LocksCreditAccount;

    public static function models(): array
    {
        return [Transaction::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateTransactionRuleset::class;
    }

    public function performAction(): Model
    {
        $creditAccountId = $this->lockCreditAccount($this->data['id']);

        $transaction = resolve_static(Transaction::class, 'query')
            ->whereKey($this->data['id'])
            ->first();

        $amount = $transaction->getRawOriginal('amount');
        $transaction->fill($this->data);
        $transaction->save();

        if (bccomp($amount, (string) data_get($transaction->getAttributes(), 'amount'), 9) !== 0) {
            $transaction->calculateBalance()->save();

            if (! is_null($creditAccountId)) {
                CalculateContactBankConnectionBalance::make([
                    'id' => $creditAccountId,
                ])
                    ->validate()
                    ->execute();
            }
        }

        return $transaction->withoutRelations()->fresh();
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

    protected function validateData(): void
    {
        parent::validateData();

        $transaction = resolve_static(Transaction::class, 'query')
            ->whereKey($this->getData('id'))
            ->whereRelation('bankConnection', 'is_cash_book', true)
            ->first();

        if (! $transaction) {
            return;
        }

        // The form sends every field, only a changed one is refused.
        $amount = $transaction->getRawOriginal('amount');
        $transaction->fill($this->data);
        $changed = array_keys(array_filter([
            'currency_id' => $transaction->isDirty('currency_id'),
            'value_date' => $transaction->isDirty('value_date'),
            'booking_date' => $transaction->isDirty('booking_date'),
            'amount' => bccomp($amount, $this->getData('amount') ?? $amount) !== 0,
            'purpose' => $transaction->isDirty('purpose'),
            // An ignored booking would leave the accounting.
            'is_ignored' => $transaction->isDirty('is_ignored') && $transaction->is_ignored,
        ]));

        if ($changed) {
            throw ValidationException::withMessages(array_fill_keys(
                $changed,
                ['A booking of a cash book cannot be changed. Correct it with a counter booking.']
            ))
                ->errorBag('updateTransaction');
        }
    }
}
