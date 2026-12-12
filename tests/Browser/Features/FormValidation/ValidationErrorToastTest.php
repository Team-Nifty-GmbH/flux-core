<?php

use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Form;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Api\PendingAwaitablePage;

class ValidationErrorToastTestForm extends Form
{
    #[Locked]
    public ?int $id = 1;

    public ?string $name = null;
}

class ValidationErrorToastTestComponent extends Component
{
    use FluxErp\Traits\Livewire\Actions;

    public ValidationErrorToastTestForm $form;

    public function render(): string
    {
        return <<<'HTML'
        <div class="p-6">
            <x-input wire:model="form.name" :label="__('Name')" />
        </div>
        HTML;
    }

    public function fail(string $field): bool
    {
        exception_to_notifications(
            ValidationException::withMessages([$field => 'Toast me once.']),
            $this,
            form: $this->form
        );

        return false;
    }
}

function countToasts(AwaitableWebpage|PendingAwaitablePage $page, string $field): int
{
    $page->script(<<<JS
        () => Livewire.all().find(c => c.name === 'validation-error-toast-test').\$wire.fail('{$field}')
    JS);

    waitForCondition($page, <<<'JS'
        () => document.body.innerText.includes('Toast me once.')
    JS);

    usleep(500000);

    return $page->script(<<<'JS'
        () => document.body.innerText.split('Toast me once.').length - 1
    JS);
}

beforeEach(function (): void {
    Livewire\Livewire::component('validation-error-toast-test', ValidationErrorToastTestComponent::class);
});

test('an error on a locked form field is toasted once', function (): void {
    $page = visitLivewire(ValidationErrorToastTestComponent::class)->assertNoSmoke();

    expect(countToasts($page, 'id'))->toBe(1);
});

test('an error on a field outside the form is toasted once', function (): void {
    $page = visitLivewire(ValidationErrorToastTestComponent::class)->assertNoSmoke();

    expect(countToasts($page, 'unknown'))->toBe(1);
});
