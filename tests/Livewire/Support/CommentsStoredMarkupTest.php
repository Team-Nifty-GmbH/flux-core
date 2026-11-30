<?php

use FluxErp\Livewire\Ticket\Comments;
use FluxErp\Models\Comment;
use FluxErp\Models\Ticket;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

test('comments stored before sanitizing are sanitized when loaded', function (): void {
    $ticket = Ticket::factory()->create([
        'authenticatable_type' => morph_alias(get_class($this->user)),
        'authenticatable_id' => $this->user->getKey(),
    ]);

    $parent = Comment::query()->create([
        'model_type' => morph_alias(Ticket::class),
        'model_id' => $ticket->getKey(),
        'comment' => '<p>Parent</p>',
        'is_internal' => false,
        'is_sticky' => true,
    ]);
    $child = Comment::query()->create([
        'model_type' => morph_alias(Ticket::class),
        'model_id' => $ticket->getKey(),
        'parent_id' => $parent->getKey(),
        'comment' => '<p>Child</p>',
        'is_internal' => false,
    ]);

    // Rows written before comments were sanitized on save
    DB::table('comments')->where('id', $parent->getKey())->update([
        'comment' => '<p>Parent <strong>text</strong></p><img src="x" onerror="alert(1)"><script>alert(2)</script>',
    ]);
    DB::table('comments')->where('id', $child->getKey())->update([
        'comment' => '<p>Child</p><a href="javascript:alert(3)">Link</a>',
    ]);

    $component = Livewire::withoutLazyLoading()
        ->test(Comments::class, ['modelId' => $ticket->getKey()]);

    $comments = $component->instance()->loadComments();
    $sticky = $component->instance()->loadStickyComments();

    expect(Arr::get($comments, 'data.0.comment'))->toBe('<p>Parent <strong>text</strong></p><img src="x" />')
        ->and(Arr::get($comments, 'data.0.children.0.comment'))->toBe('<p>Child</p><a>Link</a>')
        ->and(Arr::get($sticky, '0.comment'))->toBe('<p>Parent <strong>text</strong></p><img src="x" />');
});
