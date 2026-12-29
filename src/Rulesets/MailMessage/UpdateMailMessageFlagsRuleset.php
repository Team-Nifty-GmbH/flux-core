<?php

namespace FluxErp\Rulesets\MailMessage;

use FluxErp\Enums\CommunicationTypeEnum;
use FluxErp\Models\Communication;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class UpdateMailMessageFlagsRuleset extends FluxRuleset
{
    protected static ?string $model = Communication::class;

    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Communication::class])
                    ->where('communication_type_enum', CommunicationTypeEnum::Mail),
            ],
            'is_seen' => 'required_without:is_flagged|boolean',
            'is_flagged' => 'required_without:is_seen|boolean',
        ];
    }
}
