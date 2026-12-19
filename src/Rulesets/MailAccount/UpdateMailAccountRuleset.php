<?php

namespace FluxErp\Rulesets\MailAccount;

use FluxErp\Mail\MailDriverManager;
use FluxErp\Models\MailAccount;
use FluxErp\Models\Tenant;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;
use Illuminate\Validation\Rule;

class UpdateMailAccountRuleset extends FluxRuleset
{
    protected static ?string $model = MailAccount::class;

    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => MailAccount::class]),
            ],
            'tenant_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => Tenant::class]),
            ],
            'name' => 'sometimes|required|string|max:255',
            'protocol' => [
                'nullable',
                'string',
                'max:255',
                Rule::in(app(MailDriverManager::class)->driverNames()),
            ],
            'username' => 'nullable|string|max:255',
            'password' => 'exclude_if:password,null|string|max:255',
            'host' => 'nullable|string|max:255',
            'port' => 'nullable|integer',
            'encryption' => 'nullable|string|max:255|in:ssl,tls',
            'smtp_mailer' => 'nullable|string|max:255',
            'smtp_email' => 'nullable|string',
            'smtp_from_name' => 'nullable|string|max:255',
            'smtp_reply_to' => 'nullable|string|email|max:255',
            'smtp_user' => 'nullable|string|max:255',
            'smtp_password' => 'exclude_if:smtp_password,null|string|max:255',
            'smtp_host' => 'nullable|string|max:255',
            'smtp_port' => 'nullable|integer',
            'smtp_encryption' => 'nullable|string|max:255|in:ssl,tls',
            'has_auto_assign' => 'boolean',
            'has_o_auth' => 'boolean',
            'has_valid_certificate' => 'boolean',
            'smtp_has_valid_certificate' => 'boolean',
        ];
    }
}
