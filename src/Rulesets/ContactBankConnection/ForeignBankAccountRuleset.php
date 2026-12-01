<?php

namespace FluxErp\Rulesets\ContactBankConnection;

use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\Country;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class ForeignBankAccountRuleset extends FluxRuleset
{
    protected static ?string $model = ContactBankConnection::class;

    public function rules(): array
    {
        return [
            'account_number' => 'string|nullable|max:34',
            'bank_code' => 'string|nullable|max:35',
            'bank_country_id' => [
                'integer',
                'nullable',
                app(ModelExists::class, ['model' => Country::class]),
            ],
        ];
    }
}
