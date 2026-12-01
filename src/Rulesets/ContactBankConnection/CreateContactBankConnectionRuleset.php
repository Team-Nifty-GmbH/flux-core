<?php

namespace FluxErp\Rulesets\ContactBankConnection;

use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Country;
use FluxErp\Rules\Bic;
use FluxErp\Rules\Iban;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class CreateContactBankConnectionRuleset extends FluxRuleset
{
    protected static ?string $model = ContactBankConnection::class;

    public static function getRules(): array
    {
        return array_merge(
            resolve_static(BankConnectionRuleset::class, 'getRules'),
            resolve_static(ForeignBankAccountRuleset::class, 'getRules'),
            parent::getRules()
        );
    }

    public function rules(): array
    {
        return [
            'uuid' => 'nullable|string|uuid|unique:bank_connections,uuid',
            'contact_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Contact::class]),
            ],
            'iban' => [
                'exclude_if:is_credit_account,true',
                'required_without:account_number',
                'nullable',
                'string',
                app(Iban::class),
            ],
            'bank_code' => 'required_with:account_number|string|nullable|max:35',
            'bank_country_id' => [
                'required_with:account_number',
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Country::class]),
            ],
            'bic' => [
                'required_with:account_number',
                'string',
                'nullable',
                app(Bic::class),
            ],
            'bank_name' => [
                'required_if_accepted:is_credit_account',
                'string',
                'nullable',
            ],
            'is_credit_account' => 'boolean',
        ];
    }
}
