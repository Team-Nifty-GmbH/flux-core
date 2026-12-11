<?php

namespace FluxErp\Rulesets\SepaMandate;

use FluxErp\Enums\SepaMandateTypeEnum;
use FluxErp\Models\Contact;
use FluxErp\Models\ContactBankConnection;
use FluxErp\Models\SepaMandate;
use FluxErp\Models\Tenant;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;
use Illuminate\Validation\Rule;

class CreateSepaMandateRuleset extends FluxRuleset
{
    protected static ?string $model = SepaMandate::class;

    public function rules(): array
    {
        return [
            'uuid' => 'nullable|string|uuid|unique:sepa_mandates,uuid',
            'contact_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Contact::class]),
            ],
            'tenant_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Tenant::class]),
            ],
            'contact_bank_connection_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => ContactBankConnection::class]),
            ],
            'sepa_mandate_type_enum' => [
                'required',
                Rule::enum(SepaMandateTypeEnum::class),
            ],
            'mandate_reference_number' => 'nullable|string|max:255',
            'signed_date' => 'sometimes|date|nullable',
        ];
    }
}
