<?php

use FluxErp\Livewire\Auth\Login;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Livewire\Features\SupportFileUploads\MissingFileUploadsTraitException;

beforeEach(function (): void {
    $this->reported = [];
    $this->handler = app(ExceptionHandler::class);
    $this->handler->reportable(function (Throwable $exception): void {
        $this->reported[] = $exception;
    });
    $this->exception = new MissingFileUploadsTraitException(app(Login::class));
});

test('an upload to a component without file uploads is a bad request for guests', function (): void {
    auth()->logout();

    $this->handler->report($this->exception);

    expect($this->reported)->toBe([])
        ->and($this->handler->render(request(), $this->exception)->getStatusCode())->toBe(400);
});

test('an upload to a component without file uploads is still reported for users', function (): void {
    $this->actingAs($this->user);

    $this->handler->report($this->exception);

    expect($this->reported)->toBe([$this->exception]);
});
