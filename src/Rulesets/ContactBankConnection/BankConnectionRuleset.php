<?php

namespace FluxErp\Rulesets\ContactBankConnection;

use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Country;
use FluxErp\Rules\Bic;
use FluxErp\Rules\Iban;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class BankConnectionRuleset extends FluxRuleset
{
    protected static ?string $model = ContactBankConnection::class;

    public function rules(): array
    {
        return [
            'iban' => [
                'nullable',
                'string',
                app(Iban::class),
            ],
            'account_number' => 'string|nullable|max:34',
            'bank_code' => 'string|nullable|max:35',
            'bank_country_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Country::class]),
            ],
            'account_holder' => 'string|nullable|max:255',
            'bank_name' => 'string|nullable|max:255',
            'bic' => [
                'string',
                'nullable',
                app(Bic::class),
            ],
        ];
    }
}
