<?php

namespace FluxErp\Actions\ContactBankConnection;

use FluxErp\Actions\FluxAction;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Country;
use FluxErp\Rules\NationalBankCode;
use FluxErp\Rulesets\ContactBankConnection\CreateContactBankConnectionRuleset;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateContactBankConnection extends FluxAction
{
    public static function models(): array
    {
        return [ContactBankConnection::class];
    }

    protected function getRulesets(): string|array
    {
        return CreateContactBankConnectionRuleset::class;
    }

    public function performAction(): ContactBankConnection
    {
        if ($this->getData('is_credit_account')) {
            $this->data['balance'] = 0;
        }

        $contactBankConnection = app(ContactBankConnection::class, ['attributes' => $this->data]);
        $contactBankConnection->save();

        return $contactBankConnection->refresh();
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

        if (! is_null($this->getData('bank_code'))) {
            Validator::validate($this->data, [
                'bank_code' => app(NationalBankCode::class, [
                    'countryIso' => resolve_static(Country::class, 'query')
                        ->whereKey($this->getData('bank_country_id'))
                        ->value('iso_alpha2'),
                ]),
            ]);
        }
    }
}
