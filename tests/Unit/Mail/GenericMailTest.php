<?php

use FluxErp\Mail\GenericMail;
use FluxErp\Models\MailAccount;
use FluxErp\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;

beforeEach(function (): void {
    Storage::fake('public');
    $this->tenant = Tenant::factory()->create();
});

test('the logo carries its size as attributes for outlook', function (): void {
    $this->tenant
        ->addMedia(UploadedFile::fake()->image('logo.png', 1319, 1080))
        ->toMediaCollection('logo_small');

    $html = (new GenericMail(['html_body' => '<p>Body</p>'], tenant: $this->tenant))->render();

    expect($html)->toMatch('/<img[^>]*\swidth="100"[^>]*\sheight="82"/');
});

test('a logo smaller than the box keeps its own size', function (): void {
    $this->tenant
        ->addMedia(UploadedFile::fake()->image('logo.png', 40, 20))
        ->toMediaCollection('logo_small');

    $html = (new GenericMail(['html_body' => '<p>Body</p>'], tenant: $this->tenant))->render();

    expect($html)->toMatch('/<img[^>]*\swidth="40"[^>]*\sheight="20"/');
});

test('a logo without readable dimensions renders without size attributes', function (): void {
    $this->tenant
        ->addMedia(UploadedFile::fake()->createWithContent(
            'logo.svg',
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>'
        ))
        ->toMediaCollection('logo_small');

    $html = (new GenericMail(['html_body' => '<p>Body</p>'], tenant: $this->tenant))->render();

    expect($html)
        ->toContain('<img')
        ->not->toMatch('/<img[^>]*\swidth="/');
});

test('an unreadable logo file still renders the mail', function (): void {
    $this->tenant
        ->addMedia(UploadedFile::fake()->createWithContent('logo.png', ''))
        ->toMediaCollection('logo_small');

    $html = (new GenericMail(['html_body' => '<p>Body</p>'], tenant: $this->tenant))->render();

    expect($html)
        ->toContain('Body</p>')
        ->not->toMatch('/<img[^>]*\swidth="/');
});

test('a tenant without logo still renders the mail', function (): void {
    $html = (new GenericMail(['html_body' => '<p>Body</p>'], tenant: $this->tenant))->render();

    expect($html)
        ->toContain('Body</p>')
        ->not->toMatch('/<img[^>]*\swidth="/');
});

test('the mail text is not evaluated as a template', function (): void {
    $mail = new GenericMail(
        [
            'subject' => 'Order {{ strtoupper($name) }}',
            'html_body' => '<p>@php echo strrev(\'detucexe\'); @endphp {!! strtoupper($name) !!}</p>',
        ],
        ['name' => 'John'],
        $this->tenant
    );

    $mail->build();

    expect((string) data_get($mail->mailMessageForm, 'subject'))
        ->toBe('Order {{ strtoupper($name) }}')
        ->and((string) data_get($mail->mailMessageForm, 'html_body'))
        ->not->toContain('executed')
        ->not->toContain('JOHN')
        ->toContain('@php');
});

test('a mail sent through a mail account uses the tenant of that account', function (): void {
    $mailAccount = MailAccount::factory()->create(['tenant_id' => $this->tenant->getKey()]);

    $mail = new GenericMail([
        'mail_account_id' => $mailAccount->getKey(),
        'html_body' => '<p>Body</p>',
    ]);

    expect($mail->tenant->getKey())->toBe($this->tenant->getKey());
});

test('the footer names the tenant when nothing else is given', function (): void {
    // A faker name with an apostrophe is escaped differently in the rendered mail than by e().
    $this->tenant->update(['name' => 'Sample Tenant']);

    $html = (new GenericMail(['html_body' => '<p>Body</p>'], tenant: $this->tenant))->render();

    expect($html)->toContain('© ' . date('Y') . ' ' . e($this->tenant->name));
});

test('a mail footer handed to the view replaces the default line, escaped and line by line', function (): void {
    View::composer('flux::emails.generic', function ($view): void {
        $view->with('mailFooter', "Muster GmbH\nAmtsgericht Kempten HRB 1234\n<b>bold</b>");
    });

    $html = (new GenericMail(['html_body' => '<p>Body</p>'], tenant: $this->tenant))->render();

    expect($html)
        ->toContain('Muster GmbH<br>')
        ->toContain('Amtsgericht Kempten HRB 1234')
        ->toContain('&lt;b&gt;bold&lt;/b&gt;')
        ->not->toContain('<b>bold</b>')
        ->not->toContain('© ' . date('Y'));
});
