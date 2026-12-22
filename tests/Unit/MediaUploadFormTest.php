<?php

use FluxErp\Livewire\Forms\MediaUploadForm;
use Livewire\Component;

test('only the staged file is readable from outside the form', function (): void {
    $form = new MediaUploadForm(new class() extends Component {}, 'form');
    $form->force();

    expect($form->file)->toBeNull()
        ->and(fn () => $form->force)->toThrow(Error::class, 'Cannot access protected property');
});
