<?php

use FluxErp\Models\EmailTemplate;

test('a variable picked from the subject menu is saved as a placeholder', function (): void {
    $template = EmailTemplate::factory()->create([
        'model_type' => null,
        'subject' => '<p>Invoice </p>',
    ]);

    $page = visit(route('settings.email-templates'))
        ->assertNoSmoke();

    $page->script("() => Livewire.getByName('settings.email-templates')[0].edit({$template->getKey()})");

    waitForCondition(
        $page,
        "() => [...document.querySelectorAll('[x-ref^=\"editor-editor-\"][x-ref$=\"-subject\"] .ProseMirror')]
            .some((editor) => editor.textContent.includes('Invoice'))",
        10000
    );

    $page->script(<<<'JS'
        () => {
            const subject = document.querySelector('[x-ref^="editor-editor-"][x-ref$="-subject"]')
                .closest('[x-data*="setupEditor"]');
            subject.querySelector('#controlPanel button').click();
        }
    JS);

    $page->click(__('Current User Name'));

    waitForCondition(
        $page,
        "() => document.querySelector('[x-ref^=\"editor-editor-\"][x-ref$=\"-subject\"] [data-type=\"blade-variable\"]') !== null",
        10000
    );

    $page->script("async () => await Livewire.getByName('settings.email-templates')[0].save()");
    $page->assertNoJavascriptErrors();

    $subject = (string) $template->refresh()->subject;

    expect($subject)
        ->toContain('data-type="blade-variable"')
        ->toContain('data-value="__global__.current_user_name"')
        ->and(render_mail_subject($subject, [], true))
        ->toBe('Invoice' . $this->user->name);
});
