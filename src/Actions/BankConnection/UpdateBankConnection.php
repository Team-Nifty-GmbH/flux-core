<?php

namespace FluxErp\Actions\BankConnection;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\BankConnection;
use FluxErp\Rulesets\BankConnection\UpdateBankConnectionRuleset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class UpdateBankConnection extends FluxAction
{
    public static function models(): array
    {
        return [BankConnection::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateBankConnectionRuleset::class;
    }

    public function performAction(): Model
    {
        $bankConnection = resolve_static(BankConnection::class, 'query')
            ->whereKey($this->data['id'])
            ->first();

        $bankConnection->fill($this->data);
        $bankConnection->save();

        return $bankConnection->withoutRelations()->fresh();
    }

    protected function validateData(): void
    {
        parent::validateData();

        // Switching the protection off for a moment would undo it.
        if ($this->getData('is_cash_book') === false
            && resolve_static(BankConnection::class, 'query')
                ->whereKey($this->getData('id'))
                ->where('is_cash_book', true)
                ->whereHas('transactions')
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'is_cash_book' => [__('A cash book with bookings stays a cash book.')],
            ])
                ->errorBag('updateBankConnection');
        }
    }
}
