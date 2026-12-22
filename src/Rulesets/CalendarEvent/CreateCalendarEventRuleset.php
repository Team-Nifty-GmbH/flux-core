<?php

namespace FluxErp\Rulesets\CalendarEvent;

use FluxErp\Enums\CalendarEventStatusEnum;
use FluxErp\Models\Calendar;
use FluxErp\Models\CalendarEvent;
use FluxErp\Rules\EnumRule;
use FluxErp\Rules\ModelExists;
use FluxErp\Rules\MorphClassExists;
use FluxErp\Rules\MorphExists;
use FluxErp\Rulesets\FluxRuleset;
use FluxErp\Traits\Model\Calendar\HasCalendarEvents;

class CreateCalendarEventRuleset extends FluxRuleset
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
            'calendar_id' => [
                'required',
                'integer',
                app(ModelExists::class, ['model' => Calendar::class]),
            ],
            'model_type' => [
                'required_with:model_id',
                'nullable',
                'string',
                app(MorphClassExists::class, ['uses' => HasCalendarEvents::class]),
            ],
            'model_id' => [
                'required_with:model_type',
                'nullable',
                'integer',
                app(MorphExists::class),
            ],
            'title' => 'required|string',
            'status' => [
                'sometimes',
                'required',
                app(EnumRule::class, ['type' => CalendarEventStatusEnum::class]),
            ],
            'description' => 'string|nullable',
            'location' => 'string|max:255|nullable',
            'reminder_minutes' => 'integer|min:0|max:4294967295|nullable',
            'start' => 'required|date',
            'end' => 'required|date|after_or_equal:start',
            'is_all_day' => 'boolean',
            'has_taken_place' => 'boolean',
            'extended_props' => 'array|nullable',
            'excluded' => 'array|nullable',
            'excluded.*' => 'date',
        ];
    }
}
