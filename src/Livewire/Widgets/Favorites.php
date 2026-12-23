<?php

namespace FluxErp\Livewire\Widgets;

use FluxErp\Livewire\Dashboard\Dashboard;
use FluxErp\Traits\Livewire\Widget\Widgetable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class Favorites extends Component
{
    use Widgetable;

    public static function getCategory(): ?string
    {
        return 'System';
    }

    public static function dashboardComponent(): array|string
    {
        return Dashboard::class;
    }

    public function render(): View|Factory
    {
        return view(
            'flux::livewire.widgets.favorites',
            [
                'favorites' => auth()->user()
                    ->favorites()
                    ->get(['id', 'name', 'url']),
            ]
        );
    }
}
