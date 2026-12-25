<?php

use FluxErp\Models\MailAccount;
use Illuminate\Support\Arr;

function smtpStreamTimeout(): float
{
    return app(MailAccount::class)
        ->fill([
            'smtp_mailer' => 'smtp',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 587,
            'smtp_email' => 'sender@example.com',
        ])
        ->mailer()
        ->getSymfonyTransport()
        ->getStream()
        ->getTimeout();
}

test('the smtp connection of a mail account gives up after sixty seconds', function (): void {
    expect(config('flux.mail.smtp_timeout'))->toBe(60)
        ->and(smtpStreamTimeout())->toBe(60.0);
});

test('the smtp connection of a mail account falls back to sixty seconds without a config value', function (): void {
    config(['flux.mail' => Arr::except(config('flux.mail'), 'smtp_timeout')]);

    expect(smtpStreamTimeout())->toBe(60.0);

    config(['flux.mail.smtp_timeout' => 0]);

    expect(smtpStreamTimeout())->toBe(60.0);
});

test('the smtp timeout of a mail account can be configured', function (): void {
    config(['flux.mail.smtp_timeout' => 45]);

    expect(smtpStreamTimeout())->toBe(45.0);
});
