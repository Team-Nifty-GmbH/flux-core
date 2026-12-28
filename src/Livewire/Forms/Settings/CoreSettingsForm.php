<?php

namespace FluxErp\Livewire\Forms\Settings;

use FluxErp\Enums\TimeFrameEnum;
use FluxErp\Settings\CoreSettings;
use FluxErp\Support\Livewire\Attributes\RenderAs;
use FluxErp\Traits\Model\Commentable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

class CoreSettingsForm extends SettingsForm
{
    public bool $formal_salutation = false;

    public bool $install_done = false;

    #[RenderAs(
        type: RenderAs::SELECT,
        options: [
            'multiple' => true,
            ':options' => '\\FluxErp\\Livewire\\Forms\\Settings\\CoreSettingsForm::commentModelOptions()',
        ],
        label: 'Comments with answer to customer',
    )]
    public array $customer_comment_models = [];

    #[RenderAs(
        type: RenderAs::SELECT,
        options: [
            ':options' => '\\FluxErp\\Livewire\\Forms\\Settings\\CoreSettingsForm::timeFrameOptions()',
        ],
        label: 'Dashboard time frame',
    )]
    public string $dashboard_time_frame = TimeFrameEnum::ThisMonth;

    public ?string $license_key = null;

    #[RenderAs(type: RenderAs::TOGGLE, label: 'Show notifications as pop-up')]
    public bool $notification_popups = true;

    #[RenderAs(RenderAs::TOGGLE, label: 'Show employees the corrections of their work times')]
    public bool $show_work_time_corrections = false;

    public static function commentModelOptions(): array
    {
        return collect(Relation::morphMap())
            ->filter(fn (string $class): bool => in_array(
                Commentable::class,
                class_uses_recursive(resolve_static($class, 'class'))
            ))
            ->keys()
            ->map(fn (string $alias): array => ['label' => __(Str::headline($alias)), 'value' => $alias])
            ->sortBy('label')
            ->values()
            ->all();
    }

    public static function timeFrameOptions(): array
    {
        return collect(resolve_static(TimeFrameEnum::class, 'valuesLocalized'))
            ->reject(fn (array $option): bool => data_get($option, 'value') === TimeFrameEnum::Custom)
            ->values()
            ->all();
    }

    public function getSettingsClass(): string
    {
        return CoreSettings::class;
    }
}
