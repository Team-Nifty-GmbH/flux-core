<?php

namespace FluxErp\Rulesets\MailMessage;

use FluxErp\Enums\CommunicationTypeEnum;
use FluxErp\Models\Communication;
use FluxErp\Models\EmailTemplate;
use FluxErp\Models\Language;
use FluxErp\Models\MailAccount;
use FluxErp\Models\Tenant;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\Communication\CommunicatablesRuleset;
use FluxErp\Rulesets\FluxRuleset;

class SendMailRuleset extends FluxRuleset
{
    public static function getRules(): array
    {
        return array_merge(
            parent::getRules(),
            resolve_static(CommunicatablesRuleset::class, 'getRules'),
        );
    }

    public function rules(): array
    {
        return [
            'mail_account_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => MailAccount::class]),
            ],
            'tenant_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => Tenant::class]),
            ],
            'template_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => EmailTemplate::class]),
            ],
            'language_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => Language::class]),
            ],
            'reply_to_communication_id' => [
                'nullable',
                'integer',
                app(ModelExists::class, ['model' => Communication::class])
                    ->where('communication_type_enum', CommunicationTypeEnum::Mail),
            ],
            'to' => 'required|array',
            'to.*' => 'email|distinct',
            'cc' => 'nullable|array',
            'cc.*' => 'email|distinct',
            'bcc' => 'nullable|array',
            'bcc.*' => 'email|distinct',
            'from_name' => 'nullable|string|max:255',
            'subject' => 'nullable|string|max:255',
            'text_body' => 'exclude_if:text_body,null|nullable|string',
            'html_body' => 'nullable|string',
            'attachments' => 'nullable|array',
            'blade_parameters' => 'nullable',
            'blade_parameters_serialized' => 'boolean',
            'queue' => 'boolean',
        ];
    }
}
