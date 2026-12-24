<?php

namespace FluxErp\Traits\Action;

use FluxErp\Models\Country;
use FluxErp\Rules\NationalBankCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;

trait ValidatesForeignBankAccount
{
    protected function normalizeForeignBankAccount(): void
    {
        foreach (['account_number', 'bank_code'] as $key) {
            if (is_string($this->getData($key))) {
                $this->data[$key] = NationalBankCode::normalize($this->getData($key));
            }
        }
    }

    // Values not sent fall back to the stored model, so a partial update is validated as a whole.
    protected function validateForeignBankAccount(?Model $stored = null): void
    {
        $keys = ['account_number', 'bank_code', 'bank_country_id', 'bic'];
        if (! array_intersect_key($this->data, array_flip($keys))) {
            return;
        }

        $merged = array_merge($stored?->only($keys) ?? [], $this->data);

        Validator::validate($merged, [
            'bank_code' => [
                'required_with:account_number',
                'nullable',
                app(NationalBankCode::class, [
                    'countryIso' => resolve_static(Country::class, 'query')
                        ->whereKey(data_get($merged, 'bank_country_id'))
                        ->value('iso_alpha2'),
                ]),
            ],
            'bank_country_id' => 'required_with:account_number',
            'bic' => 'required_with:account_number',
        ]);
    }
}
