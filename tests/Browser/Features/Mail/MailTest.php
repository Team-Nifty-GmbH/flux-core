<?php

use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Api\PendingAwaitablePage;

/**
 * Headless Chromium starts with its cursor at 0,0, which is on the sidebar, and
 * fires a mouseover there once the page has loaded. When Alpine is listening by
 * then, the sidebar expands over the folder column and covers the New Email
 * button; the click waits for the button forever and never moves the cursor
 * away. Moving the cursor into the content area closes the sidebar again.
 */
function visitMailPage(): AwaitableWebpage|PendingAwaitablePage
{
    return visit(route('mail'))
        ->assertNoSmoke()
        ->hover('main >> nth=0');
}

test('mail page loads without js errors', function (): void {
    visit(route('mail'))
        ->assertNoSmoke();
});

test('new email button opens a blank compose modal', function (): void {
    $page = visitMailPage();

    $page->click(__('New Email'));

    waitForCondition(
        $page,
        "() => {
            const modal = document.getElementById('edit-mail');

            return modal && getComputedStyle(modal).display !== 'none';
        }",
        10000
    )->assertNoJavascriptErrors();
});

test('compose to field suggests matching addresses', function (): void {
    grantModelPermissions($this->user);

    $contact = FluxErp\Models\Contact::factory()->create();
    FluxErp\Models\Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'suggestme@example.com',
        'is_main_address' => true,
    ]);

    $page = visitMailPage();

    $page->click(__('New Email'));

    waitForCondition(
        $page,
        "() => {
            const modal = document.getElementById('edit-mail');

            return modal && getComputedStyle(modal).display !== 'none';
        }",
        10000
    );

    $page->fill('#edit-mail input >> nth=0', 'suggestme');

    waitForCondition(
        $page,
        "() => [...document.querySelectorAll('li')]
            .some((item) => item.textContent.includes('suggestme@example.com'))",
        10000
    )->assertNoJavascriptErrors();
});

test('selecting a suggestion adds a recipient pill', function (): void {
    grantModelPermissions($this->user);

    $contact = FluxErp\Models\Contact::factory()->create();
    FluxErp\Models\Address::factory()->create([
        'contact_id' => $contact->getKey(),
        'email_primary' => 'pickme@example.com',
        'is_main_address' => true,
    ]);

    $page = visitMailPage();

    $page->click(__('New Email'));

    waitForCondition(
        $page,
        "() => {
            const modal = document.getElementById('edit-mail');

            return modal && getComputedStyle(modal).display !== 'none';
        }",
        10000
    );

    $page->fill('#edit-mail input >> nth=0', 'pickme');

    waitForCondition(
        $page,
        "() => [...document.querySelectorAll('li')]
            .some((item) => item.textContent.includes('pickme@example.com'))",
        10000
    );

    $page->click('li[dusk="flux_pillbox_option"]');

    waitForCondition(
        $page,
        "() => [...document.querySelectorAll('#edit-mail span')]
            .some((item) => item.textContent.trim() === 'pickme@example.com')",
        10000
    )->assertNoJavascriptErrors();
});

test('typing a free email address adds a recipient pill on enter', function (): void {
    $page = visitMailPage();

    $page->click(__('New Email'));

    waitForCondition(
        $page,
        "() => {
            const modal = document.getElementById('edit-mail');

            return modal && getComputedStyle(modal).display !== 'none';
        }",
        10000
    );

    $page->fill('#edit-mail input >> nth=0', 'freetext@example.com');
    $page->keys('#edit-mail input >> nth=0', 'Enter');

    waitForCondition(
        $page,
        "() => [...document.querySelectorAll('#edit-mail span')]
            .some((item) => item.textContent.trim() === 'freetext@example.com')",
        10000
    )->assertNoJavascriptErrors();
});

test('recipient pill survives closing an autocomplete dropdown', function (): void {
    $page = visitMailPage();

    $page->click(__('New Email'));

    waitForCondition(
        $page,
        "() => {
            const modal = document.getElementById('edit-mail');

            return modal && getComputedStyle(modal).display !== 'none';
        }",
        10000
    );

    $page->fill('#edit-mail input >> nth=0', 'keepme@example.com');
    $page->keys('#edit-mail input >> nth=0', 'Enter');

    waitForCondition(
        $page,
        "() => [...document.querySelectorAll('#edit-mail span')]
            .some((item) => item.textContent.trim() === 'keepme@example.com')",
        10000
    );

    // open the bcc dropdown, then close it again - the bubbling close
    // event must not clear the form
    $page->fill('#edit-mail input >> nth=2', 'something');
    $page->script('() => new Promise((r) => setTimeout(r, 600))');
    $page->keys('#edit-mail input >> nth=2', 'Escape');
    $page->script('() => new Promise((r) => setTimeout(r, 1500))');

    waitForCondition(
        $page,
        "() => [...document.querySelectorAll('#edit-mail span')]
            .some((item) => item.textContent.trim() === 'keepme@example.com')",
        5000
    )->assertNoJavascriptErrors();
});

test('a bulk mail with an unchanged template renders the template per recipient', function (): void {
    config(['queue.default' => 'sync']);
    Illuminate\Support\Facades\Mail::fake();

    $template = FluxErp\Models\EmailTemplate::factory()->create([
        'model_type' => null,
        'subject' => 'Reminder {{ $name }} @if($name)(open)@endif',
        'html_body' => '<p style="text-align: left;"><span data-type="blade-variable" class="blade-variable" '
            . 'data-label="Name" data-value="strtoupper($name)">Name</span>,</p><p style="text-align: left;"></p>'
            . '<p style="text-align: left;">due on <strong>{{ str_repeat($name, 2) }}</strong> at the latest.&nbsp;</p>',
        'text_body' => null,
    ]);

    $page = visitMailPage();

    $messages = json_encode(collect(['Anna', 'Bert'])->map(fn (string $name): array => [
        'to' => [strtolower($name) . '@example.com'],
        'subject' => 'Subject',
        'html_body' => null,
        'blade_parameters' => ['name' => $name],
        'blade_parameters_serialized' => false,
        'default_template_id' => $template->getKey(),
    ])->all());

    $page->script("() => Livewire.getByName('edit-mail')[0].createMany({$messages})");

    waitForCondition(
        $page,
        "() => {
            const modal = document.getElementById('edit-mail');

            return modal && getComputedStyle(modal).display !== 'none'
                && [...modal.querySelectorAll('.ProseMirror')]
                    .some((editor) => editor.textContent.includes('at the latest'));
        }",
        10000
    );

    $page->click('#edit-mail button:has-text("' . __('Send') . '")');

    waitForCondition(
        $page,
        "() => getComputedStyle(document.getElementById('edit-mail')).display === 'none'",
        10000
    )->assertNoJavascriptErrors();

    foreach (['Anna', 'Bert'] as $name) {
        Illuminate\Support\Facades\Mail::assertQueued(
            FluxErp\Mail\GenericMail::class,
            function (FluxErp\Mail\GenericMail $mail) use ($name): bool {
                $mail->build();
                $htmlBody = (string) data_get($mail->mailMessageForm, 'html_body');

                return (string) data_get($mail->mailMessageForm, 'subject')
                        === 'Reminder ' . $name . ' (open)'
                    && str_contains($htmlBody, strtoupper($name))
                    && str_contains($htmlBody, str_repeat($name, 2));
            }
        );
    }
});
