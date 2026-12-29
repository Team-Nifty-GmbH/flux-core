<?php

namespace FluxErp\Livewire\Settings;

use FluxErp\Livewire\Forms\Settings\CoreSettingsForm;
use FluxErp\Livewire\Support\SettingsComponent;
use FluxErp\Models\Media;
use FluxErp\Settings\CoreSettings as CoreSettingsData;
use Illuminate\Contracts\View\View;

class CoreSettings extends SettingsComponent
{
    public CoreSettingsForm $coreSettingsForm;

    public function render(): View
    {
        return view('flux::livewire.settings.core-settings', [
            'mediaAwaitingMove' => app(CoreSettingsData::class)->move_media_to_private_disk
                ? 0
                : resolve_static(Media::class, 'countAwaitingMove'),
        ]);
    }

    protected function getFormPropertyName(): string
    {
        return 'coreSettingsForm';
    }
}
