<?php

namespace FluxErp\Actions\ContactBankConnection;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Rulesets\ContactBankConnection\UpdateContactBankConnectionRuleset;
use FluxErp\Traits\Action\ValidatesForeignBankAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class UpdateContactBankConnection extends FluxAction
{
    use ValidatesForeignBankAccount;

    public static function models(): array
    {
        return [ContactBankConnection::class];
    }

    protected function getRulesets(): string|array
    {
        return UpdateContactBankConnectionRuleset::class;
    }

    public function performAction(): Model
    {
        $contactBankConnection = resolve_static(ContactBankConnection::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        // If the bank connection is a credit account, it is a virtual account and therefore does not have an IBAN.
        if ($this->getData('iban') && $contactBankConnection->is_credit_account) {
            unset($this->data['iban']);
        }

        if (! is_null($this->getData('balance')) && ! $contactBankConnection->is_credit_account) {
            unset($this->data['balance']);
        }

        $contactBankConnection->fill($this->data);
        $contactBankConnection->save();

        return $contactBankConnection->withoutRelations()->fresh();
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->getData('iban'))) {
            $this->data['iban'] = Str::of($this->getData('iban'))
                ->upper()
                ->remove(' ')
                ->toString();
        }

        if (is_string($this->getData('bic'))) {
            $this->data['bic'] = Str::of($this->getData('bic'))
                ->upper()
                ->remove(' ')
                ->toString();
        }

        $this->normalizeForeignBankAccount();
    }

    protected function validateData(): void
    {
        parent::validateData();

        $contactBankConnection = resolve_static(ContactBankConnection::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        // An existing connection keeps needing an IBAN or an account number, unless it is a credit account.
        if (
            ! $contactBankConnection->is_credit_account
            && (array_key_exists('iban', $this->data) || array_key_exists('account_number', $this->data))
        ) {
            Validator::validate(
                array_merge($contactBankConnection->only(['iban', 'account_number']), $this->data),
                ['iban' => 'required_without:account_number']
            );
        }

        $this->validateForeignBankAccount($contactBankConnection);
    }
}
