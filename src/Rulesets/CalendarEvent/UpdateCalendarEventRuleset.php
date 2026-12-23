<?php

namespace FluxErp\Rulesets\CalendarEvent;

use FluxErp\Enums\CalendarEventStatusEnum;
use FluxErp\Models\Calendar;
use FluxErp\Models\CalendarEvent;
use FluxErp\Rules\EnumRule;
use FluxErp\Rules\ModelExists;
use FluxErp\Rulesets\FluxRuleset;

class UpdateCalendarEventRuleset extends FluxRuleset
{
    protected static ?string $model = CalendarEvent::class;

    public static function getRules(): array
    {
        return array_merge(
            parent::getRules(),
            resolve_static(RepeatRuleset::class, 'getRules'),
        );
    }

    public function rules(): array
    {
        return [
            'id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => CalendarEvent::class]),
            ],
            'calendar_id' => [
                'sometimes',
                'required',
                'integer',
                app(ModelExists::class, ['model' => Calendar::class, 'subject' => CalendarEvent::class]),
            ],
            'title' => 'sometimes|required|string',
            'status' => [
                'sometimes',
                'required',
                app(EnumRule::class, ['type' => CalendarEventStatusEnum::class]),
            ],
            'description' => 'string|nullable',
            'location' => 'string|max:255|nullable',
            'reminder_minutes' => 'integer|min:0|max:4294967295|nullable',
            'start' => 'required_if:confirm_option,this|required_if:confirm_option,future|date',
            'end' => 'required_if:confirm_option,this|required_if:confirm_option,future|date|after_or_equal:start',
            'is_all_day' => 'boolean',
            'has_taken_place' => 'boolean',
            'extended_props' => 'array|nullable',
            'confirm_option' => 'sometimes|required|string|in:this,future,all',
            'original_start' => 'required_if:confirm_option,this|required_if:confirm_option,future|date',
        ];
    }
}
