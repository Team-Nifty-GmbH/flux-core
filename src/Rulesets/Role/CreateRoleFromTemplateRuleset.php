<?php

namespace FluxErp\Rulesets\Role;

use FluxErp\Facades\RoleTemplate;
use FluxErp\Models\Role;
use FluxErp\Rulesets\FluxRuleset;
use Illuminate\Validation\Rule;

class CreateRoleFromTemplateRuleset extends FluxRuleset
{
    protected static ?string $model = Role::class;

    public function rules(): array
    {
        return [
            'template' => [
                'required',
                'string',
                Rule::in(array_keys(RoleTemplate::all())),
            ],
            'name' => 'required|string|max:255|unique:roles,name',
        ];
    }
}
