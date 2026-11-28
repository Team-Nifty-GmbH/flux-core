<?php

namespace FluxErp\Models\Scopes;

use FluxErp\Models\PayrollRun;
use FluxErp\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

class PayrollRunMediaScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! Auth::user() instanceof User || user_can_access_route('human-resources.payroll-runs.show')) {
            return;
        }

        $builder->whereNot($model->qualifyColumn('model_type'), morph_alias(PayrollRun::class));
    }
}
