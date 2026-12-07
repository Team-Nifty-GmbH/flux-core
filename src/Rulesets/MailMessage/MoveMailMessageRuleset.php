<?php

namespace FluxErp\Rulesets\MailMessage;

use FluxErp\Enums\CommunicationTypeEnum;
use FluxErp\Models\Communication;
use FluxErp\Models\MailFolder;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class MoveMailMessageRuleset extends FluxRuleset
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
            'mail_folder_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => MailFolder::class]),
            ],
        ];
    }
}
