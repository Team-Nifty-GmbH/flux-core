<?php

use FluxErp\Livewire\EditMail;
use FluxErp\Mail\GenericMail;
use FluxErp\Models\Contact;
use FluxErp\Models\EmailTemplate;
use FluxErp\Models\Order;
use FluxErp\Tests\Fixtures\WakeupProbe;
use Illuminate\Support\Facades\Mail;
use Laravel\SerializableClosure\SerializableClosure;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

test('renders successfully', function (): void {
    Livewire::actingAs($this->user)
        ->test(EditMail::class)
        ->assertOk();
});

test('batch send merge logic preserves individual communicatables and attachments', function (): void {
    $orderIds = [101, 102, 103];

    $mailMessages = [];
    foreach ($orderIds as $orderId) {
        $mailMessages[] = [
            'to' => ['test-' . $orderId . '@example.com'],
            'subject' => 'Order ' . $orderId,
            'html_body' => '<p>Test</p>',
            'communicatables' => [
                [
                    'communicatable_type' => 'order',
                    'communicatable_id' => $orderId,
                ],
            ],
            'attachments' => [
                ['name' => 'doc-' . $orderId . '.pdf'],
            ],
        ];
    }

    $editedMailMessage = $mailMessages[0];
    $editedMailMessage['subject'] = 'Edited Subject';

    $mergedData = [];
    foreach ($mailMessages as $mailMessage) {
        $data = $mailMessage;

        $editedWithoutTo = $editedMailMessage;
        unset($editedWithoutTo['to'], $editedWithoutTo['communicatables'], $editedWithoutTo['attachments']);
        $data = array_merge($data, array_filter($editedWithoutTo));

        $mergedData[] = $data;
    }

    foreach ($orderIds as $index => $orderId) {
        expect($mergedData[$index]['communicatables'][0]['communicatable_id'])->toBe($orderId);
        expect($mergedData[$index]['to'])->toBe(['test-' . $orderId . '@example.com']);
        expect($mergedData[$index]['attachments'][0]['name'])->toBe('doc-' . $orderId . '.pdf');
        expect($mergedData[$index]['subject'])->toBe('Edited Subject');
    }
});

test('create from session fills mail message from session data', function (): void {
    $key = 'mail_' . str()->uuid()->toString();
    session()->put($key, [
        [
            'to' => ['customer@example.com'],
            'subject' => 'Cancellation Confirmation',
            'html_body' => '<p>Test</p>',
        ],
    ]);

    Livewire::actingAs($this->user)
        ->test(EditMail::class)
        ->call('createFromSession', $key)
        ->assertOk()
        ->assertSet('mailMessage.subject', 'Cancellation Confirmation');

    expect(session()->has($key))->toBeFalse();
});

test('create from session with already consumed key fails gracefully', function (): void {
    Livewire::actingAs($this->user)
        ->test(EditMail::class)
        ->call('createFromSession', 'mail_' . str()->uuid()->toString())
        ->assertOk();
});

test('applies only templates offered for the model type', function (): void {
    $otherTemplate = EmailTemplate::factory()->create([
        'subject' => 'Other subject',
        'model_type' => morph_alias(Order::class),
    ]);
    $template = EmailTemplate::factory()->create([
        'subject' => 'Offered subject',
        'model_type' => morph_alias(Contact::class),
    ]);

    $component = Livewire::test(EditMail::class)
        ->call('create', [], morph_alias(Contact::class));

    $component->set('selectedTemplateId', $otherTemplate->getKey())
        ->call('applyTemplate')
        ->assertSet('mailMessage.subject', null);

    $component->set('selectedTemplateId', $template->getKey())
        ->call('applyTemplate')
        ->assertSet('mailMessage.subject', 'Offered subject');
});

test('does not accept template settings from the client', function (string $property, array|string $value): void {
    Livewire::test(EditMail::class)
        ->set($property, $value);
})
    ->with([
        ['emailTemplates', []],
        ['templateData', []],
        ['templateModelType', 'contact'],
    ])
    ->throws(CannotUpdateLockedPropertyException::class);

test('does not restore objects from client supplied mail parameters', function (): void {
    WakeupProbe::$wokeUp = false;

    Livewire::actingAs($this->user)
        ->test(EditMail::class)
        ->call('createMany', [[
            'to' => ['test@example.com'],
            'subject' => 'Subject',
            'html_body' => '<p>Body</p>',
            'blade_parameters_serialized' => true,
            'blade_parameters' => serialize(new WakeupProbe()),
        ]])
        ->assertSet('mailMessage.subject', 'Subject');

    expect(WakeupProbe::$wokeUp)->toBeFalse();
});

test('applying a template renders the variables of its subject as plain text', function (): void {
    $template = EmailTemplate::factory()->create([
        'subject' => '<p>Invoice <span data-type="blade-variable" data-value="order.order_number"'
            . ' data-label="Order Number">Order Number</span></p>',
    ]);

    Livewire::actingAs($this->user)
        ->test(EditMail::class)
        ->call('createFromSession', singleTemplateMailInSession($template))
        ->assertSet('mailMessage.subject', 'Invoice INV-4711');
});

test('a variable value in the subject reaches the editor as text, not markup', function (): void {
    $template = EmailTemplate::factory()->create([
        'subject' => '<p>Invoice <span data-type="blade-variable" data-value="order.order_number"'
            . ' data-label="Order Number">Order Number</span></p>',
    ]);

    Livewire::actingAs($this->user)
        ->test(EditMail::class)
        ->call('createFromSession', singleTemplateMailInSession($template, '<img src=x>'))
        ->assertSet('mailMessage.subject', 'Invoice &lt;img src=x&gt;');
});

test('a template that can not be rendered keeps the mail open with the template text', function (): void {
    $template = EmailTemplate::factory()->create([
        'subject' => 'Invoice {{ order.unknown_field }}',
    ]);

    Livewire::actingAs($this->user)
        ->test(EditMail::class)
        ->call('createFromSession', singleTemplateMailInSession($template))
        ->assertOk()
        ->assertSet('mailMessage.subject', 'Invoice {{ order.unknown_field }}');
});

function singleTemplateMailInSession(EmailTemplate $template, string $orderNumber = 'INV-4711'): string
{
    $key = 'mail_' . str()->uuid()->toString();
    session()->put($key, [[
        'to' => ['customer@example.com'],
        'html_body' => '<p>Hello</p>',
        'default_template_id' => $template->getKey(),
        'blade_parameters_serialized' => true,
        'blade_parameters' => serialize(new SerializableClosure(
            fn (): array => ['order' => (object) ['order_number' => $orderNumber]]
        )),
    ]]);

    return $key;
}

test('a bulk mail renders the template subject for every recipient', function (): void {
    config(['queue.default' => 'sync']);
    Mail::fake();

    $template = EmailTemplate::factory()->create([
        'subject' => '<p>Invoice <span data-type="blade-variable" data-value="order.order_number"'
            . ' data-label="Order Number">Order Number</span></p>',
    ]);

    $key = 'mail_' . str()->uuid()->toString();
    session()->put($key, collect(['INV-1', 'INV-2'])
        ->map(fn (string $number): array => [
            'to' => [strtolower($number) . '@example.com'],
            'subject' => 'Invoice',
            'html_body' => '<p>Hello</p>',
            'default_template_id' => $template->getKey(),
            'blade_parameters_serialized' => true,
            'blade_parameters' => serialize(new SerializableClosure(
                fn (): array => ['order' => (object) ['order_number' => $number]]
            )),
        ])
        ->all()
    );

    Livewire::actingAs($this->user)
        ->test(EditMail::class)
        ->call('createFromSession', $key)
        ->call('send');

    foreach (['INV-1', 'INV-2'] as $number) {
        Mail::assertQueued(
            GenericMail::class,
            function (GenericMail $mail) use ($number): bool {
                $mail->build();

                return $mail->hasTo(strtolower($number) . '@example.com')
                    && $mail->envelope()->subject === 'Invoice ' . $number;
            }
        );
    }
});
