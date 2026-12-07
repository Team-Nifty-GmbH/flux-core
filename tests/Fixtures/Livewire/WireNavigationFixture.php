<?php

namespace FluxErp\Tests\Fixtures\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Component;

class WireNavigationFixture extends Component
{
    public function render(): View
    {
        return view()->file(__DIR__ . '/../views/wire-navigation-fixture.blade.php');
    }
}
