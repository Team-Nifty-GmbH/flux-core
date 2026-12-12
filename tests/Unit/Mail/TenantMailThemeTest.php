<?php

use FluxErp\Enums\OrderTypeEnum;
use FluxErp\Mail\GenericMail;
use FluxErp\Mail\Order\OrderConfirmation;
use FluxErp\Models\Address;
use FluxErp\Models\Contact;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Models\Tenant;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

function mailTag(string $html, string $class): string
{
    preg_match('/<[a-z]+[^>]*class="' . $class . '"[^>]*>/', $html, $matches);

    return $matches[0] ?? '';
}

beforeEach(function (): void {
    Storage::fake('public');

    $this->tenant = Tenant::factory()->create([
        'mail_theme' => [
            'primary_color' => '#112233',
            'accent_color' => '#445566',
            'background_color' => '#f0f1f2',
            'panel_color' => '#e0e1e2',
            'border_color' => '#d0d1d2',
            'text_color' => '#101010',
            'heading_font' => 'Georgia, serif',
            'body_font' => 'Arial, sans-serif',
            'footer_text' => "Example Street 1\n[example.com](https://example.com)",
        ],
    ]);
});

test('a generic mail is styled inline with the colors and fonts of its tenant', function (): void {
    $html = (new GenericMail(
        ['html_body' => '<h1>Title</h1><p>Body</p>'],
        tenant: $this->tenant
    ))->render();

    expect(mailTag($html, 'wrapper'))->toContain('background-color: #f0f1f2')
        ->and(mailTag($html, 'inner-body'))->toContain('background-color: #e0e1e2')
        ->and(mailTag($html, 'inner-body'))->toContain('border-color: #d0d1d2')
        ->and($html)->toMatch('/<h1 style="[^"]*color: #101010/')
        ->and($html)->toMatch('/<h1 style="[^"]*font-family: Georgia, serif/')
        ->and($html)->toMatch('/<p style="[^"]*font-family: Arial, sans-serif/');
});

test('buttons and panels take the primary and accent color', function (): void {
    $html = (new GenericMail(
        ['html_body' => '<a class="button button-primary" href="#">Go</a><table class="panel"><tr><td>x</td></tr></table>'],
        tenant: $this->tenant
    ))->render();

    expect(mailTag($html, 'button button-primary'))->toContain('background-color: #112233')
        ->and(mailTag($html, 'panel'))->toContain('border-left: #445566 solid 4px');
});

test('the footer shows the footer text of the tenant', function (): void {
    $html = (new GenericMail(['html_body' => '<p>Body</p>'], tenant: $this->tenant))->render();

    expect($html)
        ->toContain('Example Street 1')
        ->toMatch('/<a href="https:\/\/example.com"[^>]*>example.com<\/a>/');
});

test('html in the footer text is escaped', function (): void {
    $this->tenant->update(['mail_theme' => ['footer_text' => '<script>alert(1)</script>']]);

    $html = (new GenericMail(['html_body' => '<p>Body</p>'], tenant: $this->tenant))->render();

    expect($html)->not->toContain('<script>alert(1)</script>');
});

test('a tenant without mail theme keeps the default look', function (): void {
    $tenant = Tenant::factory()->create(['name' => 'Example Tenant', 'mail_theme' => null]);

    $html = (new GenericMail(['html_body' => '<p>Body</p>'], tenant: $tenant))->render();

    expect(mailTag($html, 'wrapper'))->toContain('background-color: #fafafa')
        ->and(mailTag($html, 'inner-body'))->toContain('background-color: #ffffff')
        ->and($html)->toContain('© ' . date('Y') . ' Example Tenant.');
});

test('an order mail takes the theme of the order tenant', function (): void {
    $contact = Contact::factory()->create();
    $order = Order::factory()->create([
        'order_type_id' => OrderType::factory()->create([
            'order_type_enum' => OrderTypeEnum::Order,
            'is_active' => true,
        ])->getKey(),
        'address_invoice_id' => Address::factory()->create(['contact_id' => $contact->getKey()])->getKey(),
        'contact_id' => $contact->getKey(),
        'payment_type_id' => PaymentType::default()->getKey(),
        'price_list_id' => PriceList::default()->getKey(),
        'currency_id' => Currency::default()->getKey(),
        'language_id' => $this->defaultLanguage->getKey(),
        'tenant_id' => $this->tenant->getKey(),
        'total_net_price' => 0,
        'total_gross_price' => 0,
    ]);

    $html = (new OrderConfirmation($order))->render();

    expect(mailTag($html, 'wrapper'))->toContain('background-color: #f0f1f2');
});

test('system notifications use logo and theme of the default tenant', function (): void {
    Tenant::query()->update(['is_default' => false]);
    $this->tenant->update(['is_default' => true]);
    $this->tenant
        ->addMedia(UploadedFile::fake()->image('logo.png', 40, 20))
        ->toMediaCollection('logo_small');

    $html = (string) (new ResetPassword('token'))->toMail($this->user)->render();

    expect(mailTag($html, 'wrapper'))->toContain('background-color: #f0f1f2')
        ->and($html)->toMatch('/<img[^>]*src="[^"]*logo\.png"/')
        ->and($html)->toContain('Example Street 1');
});
