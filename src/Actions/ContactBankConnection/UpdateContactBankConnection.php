<?php

namespace FluxErp\Actions\ContactBankConnection;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Country;
use FluxErp\Rules\NationalBankCode;
use FluxErp\Rulesets\ContactBankConnection\UpdateContactBankConnectionRuleset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class UpdateContactBankConnection extends FluxAction
{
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

        foreach (['account_number', 'bank_code'] as $key) {
            if (is_string($this->getData($key))) {
                $this->data[$key] = preg_replace('/[\s-]+/', '', strtoupper($this->getData($key)));
            }
        }
    }

    protected function validateData(): void
    {
        parent::validateData();

        $contactBankConnection = resolve_static(ContactBankConnection::class, 'query')
            ->whereKey($this->getData('id'))
            ->first();

        // Values not sent fall back to the stored ones, so a partial update is validated as a whole.
        $merged = array_merge(
            $contactBankConnection->only(['iban', 'account_number', 'bank_code', 'bank_country_id', 'bic']),
            $this->data
        );

        $rules = [];
        if (
            ! $contactBankConnection->is_credit_account
            && (array_key_exists('iban', $this->data) || array_key_exists('account_number', $this->data))
        ) {
            $rules['iban'] = 'required_without:account_number';
        }

        if (array_intersect_key($this->data, array_flip(['account_number', 'bank_code', 'bank_country_id', 'bic']))) {
            $rules['bank_code'] = [
                'required_with:account_number',
                app(NationalBankCode::class, [
                    'countryIso' => resolve_static(Country::class, 'query')
                        ->whereKey(data_get($merged, 'bank_country_id'))
                        ->value('iso_alpha2'),
                ]),
            ];
            $rules['bank_country_id'] = 'required_with:account_number';
            $rules['bic'] = 'required_with:account_number';
        }

        if ($rules) {
            Validator::validate($merged, $rules);
        }
    }
}
