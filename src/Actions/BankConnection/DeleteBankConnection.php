<?php

namespace FluxErp\Actions\BankConnection;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\BankConnection;
use FluxErp\Rulesets\BankConnection\DeleteBankConnectionRuleset;
use Illuminate\Validation\ValidationException;

class DeleteBankConnection extends FluxAction
{
    public static function models(): array
    {
        return [BankConnection::class];
    }

    protected function getRulesets(): string|array
    {
        return DeleteBankConnectionRuleset::class;
    }

    public function performAction(): ?bool
    {
        return resolve_static(BankConnection::class, 'query')
            ->whereKey($this->data['id'])
            ->first()
            ->delete();
    }

    protected function validateData(): void
    {
        parent::validateData();

        if (resolve_static(BankConnection::class, 'query')
            ->whereKey($this->getData('id'))
            ->where('is_cash_book', true)
            ->whereHas('transactions')
            ->exists()
        ) {
            throw ValidationException::withMessages([
                'id' => [__('A cash book with bookings cannot be deleted.')],
            ])
                ->errorBag('deleteBankConnection');
        }
    }
}
