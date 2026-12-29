<?php

namespace FluxErp\Traits\Model;

use FluxErp\Rules\NationalBankCode;
use Illuminate\Database\Eloquent\Model;

trait NormalizesBankAccount
{
    protected static function bootNormalizesBankAccount(): void
    {
        static::saving(function (Model $model): void {
            foreach (['account_number', 'bank_code'] as $attribute) {
                if ($model->isDirty($attribute) && is_string($model->{$attribute})) {
                    $model->{$attribute} = NationalBankCode::normalize($model->{$attribute});
                }
            }
        });
    }
}
