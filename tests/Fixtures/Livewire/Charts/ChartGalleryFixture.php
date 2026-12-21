<?php

namespace FluxErp\Tests\Fixtures\Livewire\Charts;

use Illuminate\Contracts\View\View;
use Livewire\Component;

class ChartGalleryFixture extends Component
{
    public function render(): View
    {
        return view()->file(__DIR__ . '/../../views/chart-gallery-fixture.blade.php');
    }
}
