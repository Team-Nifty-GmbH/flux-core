<?php

use FluxErp\Livewire\Forms\MediaUploadForm;
use Livewire\Component;

test('only the staged file is readable from outside the form', function (): void {
    $form = new MediaUploadForm(new class() extends Component {}, 'form');
    $form->force();

    expect($form->file)->toBeNull()
        ->and(fn () => $form->force)->toThrow(Error::class, 'Cannot access protected property');
});

test('a staged deletion of a file that is already gone is skipped', function (): void {
    $task = FluxErp\Models\Task::factory()->create();
    $media = $task->addMedia(Illuminate\Http\UploadedFile::fake()->image('old.png'))
        ->toMediaCollection('files');
    $mediaId = $media->getKey();
    $media->delete();

    $form = new MediaUploadForm(new class() extends Component {}, 'form');
    $form->force();
    $form->fill([
        'model_type' => morph_alias(FluxErp\Models\Task::class),
        'model_id' => $task->getKey(),
        'collection_name' => 'files',
    ]);
    $form->stagedFiles = [['id' => $mediaId, 'shouldDelete' => true]];

    $form->save();

    expect($task->media()->count())->toBe(0);
});

test('a staged deletion of a file of another record is refused', function (): void {
    $task = FluxErp\Models\Task::factory()->create();
    $other = FluxErp\Models\Task::factory()->create();
    $media = $other->addMedia(Illuminate\Http\UploadedFile::fake()->image('other.png'))
        ->toMediaCollection('files');

    $form = new MediaUploadForm(new class() extends Component {}, 'form');
    $form->force();
    $form->fill([
        'model_type' => morph_alias(FluxErp\Models\Task::class),
        'model_id' => $task->getKey(),
        'collection_name' => 'files',
    ]);
    $form->stagedFiles = [['id' => $media->getKey(), 'shouldDelete' => true]];

    expect(fn () => $form->save())->toThrow(Illuminate\Validation\ValidationException::class)
        ->and($other->media()->count())->toBe(1);
});
