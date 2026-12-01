<?php

use FluxErp\Models\Media;
use FluxErp\Models\Ticket;
use FluxErp\Traits\Model\HasParentMorphClass;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;

beforeEach(function (): void {
    $this->ticket = Ticket::factory()->create([
        'authenticatable_type' => morph_alias($this->user::class),
        'authenticatable_id' => $this->user->getKey(),
    ]);

    /** @var Media $media */
    $this->media = $this->ticket->addMedia(UploadedFile::fake()->create('document.pdf', 10, 'application/pdf'))
        ->toMediaCollection('attachments', 'local');
});

test('media route serves the file when the related model is visible', function (): void {
    $this->get('/media/' . $this->media->getKey() . '/' . $this->media->file_name)
        ->assertOk();
});

test('media route 404s when the related model is hidden from the user', function (): void {
    Ticket::addGlobalScope('test_hide_ticket', function (Builder $query): void {
        $query->whereRaw('1 = 0');
    });

    try {
        $this->get('/media/' . $this->media->getKey() . '/' . $this->media->file_name)
            ->assertNotFound();
    } finally {
        Model::clearBootedModels();
    }
});

test('media route 404s when a bound model subclass hides the related model', function (): void {
    app()->bind(Ticket::class, HiddenTicketForMediaRoute::class);

    $this->get('/media/' . $this->media->getKey() . '/' . $this->media->file_name)
        ->assertNotFound();
});

class HiddenTicketForMediaRoute extends Ticket
{
    use HasParentMorphClass;

    protected $table = 'tickets';

    protected static function booted(): void
    {
        static::addGlobalScope('test_hide_ticket', function (Builder $query): void {
            $query->whereRaw('1 = 0');
        });
    }
}
