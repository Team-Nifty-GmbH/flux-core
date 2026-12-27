<?php

namespace FluxErp\Settings;

use FluxErp\Enums\TimeFrameEnum;
use Illuminate\Validation\Rule;

class CoreSettings extends FluxSettings
{
    public bool $formal_salutation;

    public bool $install_done;

    public array $customer_comment_models;

    public string $dashboard_time_frame;

    public ?string $license_key;

    public bool $move_media_to_private_disk = false;

    public bool $notification_popups;

    public bool $show_work_time_corrections = false;

    public static function group(): string
    {
        return 'flux';
    }

    public static function rules(): array
    {
        return [
            'dashboard_time_frame' => [
                'sometimes',
                'required',
                'string',
                Rule::in(
                    array_diff(
                        resolve_static(TimeFrameEnum::class, 'values'),
                        [TimeFrameEnum::Custom]
                    )
                ),
            ],
            // Switching it on needs a backup first, only the command does that
            'move_media_to_private_disk' => array_merge(
                ['sometimes', 'boolean'],
                app(static::class)->move_media_to_private_disk ? [] : ['declined']
            ),
        ];
    }
}
