<?php

use FluxErp\Traits\Livewire\Actions;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\Livewire;

class ExceptionToNotificationsTestComponent extends Component
{
    use Actions;

    public function render(): string
    {
        return '<div></div>';
    }

    public function failOnce(string $field): void
    {
        exception_to_notifications(ValidationException::withMessages([$field => 'Invalid.']), $this);
    }

    public function failTwice(): void
    {
        exception_to_notifications(ValidationException::withMessages(['first' => 'Invalid.']), $this);
        exception_to_notifications(ValidationException::withMessages(['second' => 'Invalid.']), $this);
    }
}

test('errors of an earlier request are cleared', function (): void {
    Livewire::test(ExceptionToNotificationsTestComponent::class)
        ->call('failOnce', 'first')
        ->assertHasErrors('first')
        ->call('failOnce', 'second')
        ->assertHasErrors('second')
        ->assertHasNoErrors('first');
});

test('errors of the same request are kept', function (): void {
    Livewire::test(ExceptionToNotificationsTestComponent::class)
        ->call('failTwice')
        ->assertHasErrors(['first', 'second']);
});
