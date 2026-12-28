<?php

use FluxErp\Tests\Fixtures\Livewire\FluxConfirmFixture;

test('a button asks for confirmation before it acts', function (string $button, string $question): void {
    $page = visitLivewire(FluxConfirmFixture::class)->assertNoSmoke();
    $page->script('() => new Promise(r => setTimeout(r, 1500))');

    $deleted = '() => document.querySelector(\'[data-testid="deleted"]\').textContent';
    $click = <<<JS
        () => {
            document.querySelector('[data-testid="{$button}"]').click();

            return new Promise(r => setTimeout(r, 800));
        }
    JS;
    $answer = fn (string $text): string => <<<JS
        () => {
            [...document.querySelectorAll('button')]
                .find((button) => button.offsetParent && button.textContent.trim() === '{$text}')
                .click();

            return new Promise(r => setTimeout(r, 1200));
        }
    JS;

    $page->script($click);
    $page->assertSee($question);
    expect($page->script($deleted))->toBe('0');

    $page->script($answer(__('Cancel')));
    expect($page->script($deleted))->toBe('0');

    $page->script($click);
    $page->script($answer(__('Confirm')));
    expect($page->script($deleted))->toBe('1');

    // the next click asks again
    $page->script($click);
    $page->assertSee($question);
    expect($page->script($deleted))->toBe('1');
})->with([
    'handled by Alpine' => ['alpine', 'Delete with Alpine?'],
    'handled by Livewire' => ['livewire', 'Delete with Livewire?'],
]);
