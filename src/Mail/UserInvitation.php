<?php

namespace FluxErp\Mail;

use FluxErp\Traits\Makeable;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class UserInvitation extends Mailable
{
    use Makeable, Queueable;

    public function __construct(public readonly string $url) {}

    public function content(): Content
    {
        return new Content(
            markdown: 'flux::emails.user-invitation',
            with: [
                'url' => $this->url,
            ],
        );
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('Your invitation to :app', ['app' => config('app.name')])
        );
    }
}
