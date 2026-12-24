<?php

use FluxErp\Models\MailAccount;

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

test('the smtp connection of a mail account gives up after ten seconds', function (): void {
    expect(smtpStreamTimeout())->toBe(10.0);
});

test('the smtp timeout of a mail account can be configured', function (): void {
    config(['flux.mail.smtp_timeout' => 45]);

    expect(smtpStreamTimeout())->toBe(45.0);
});
