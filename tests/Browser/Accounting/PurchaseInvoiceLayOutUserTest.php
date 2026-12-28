<?php

use FluxErp\Models\User;

test('the bank data follows the lay out user and is cleared with it', function (): void {
    $user = User::factory()->create([
        'is_active' => true,
        'language_id' => $this->defaultLanguage->getKey(),
        'account_holder' => 'Jane Doe',
        'bank_name' => 'Example Bank',
        'bic' => 'COBADEFFXXX',
        'iban' => 'DE89370400440532013000',
    ]);

    $page = visit(route('accounting.purchase-invoices'))
        ->assertNoSmoke();

    waitForCondition($page, '() => window.Livewire !== undefined', 10000);

    $component = <<<'JS'
        Livewire.all().find((component) => typeof component.$wire.purchaseInvoiceForm === 'object').$wire
    JS;

    $page->script("() => { {$component}.edit(); }");
    $page->click('Bank Data')
        ->click($this->tsSelect('purchaseInvoiceForm.lay_out_user_id'))
        ->click($this->tsSelectOption($user->refresh()->getLabel()));

    waitForCondition($page, <<<JS
        () => {
            const form = {$component}.purchaseInvoiceForm;

            return form.account_holder === 'Jane Doe'
                && form.bank_name === 'Example Bank'
                && form.bic === 'COBADEFFXXX'
                && form.iban === 'DE89370400440532013000';
        }
    JS, 10000);

    $page->script(<<<'JS'
        () => document
            .querySelector('div[x-data*="purchaseInvoiceForm.lay_out_user_id"] [x-on\\:click*="clear"]')
            .click()
    JS);

    waitForCondition($page, <<<JS
        () => {
            const form = {$component}.purchaseInvoiceForm;

            return ! form.lay_out_user_id
                && ! form.account_holder
                && ! form.bank_name
                && ! form.bic
                && ! form.iban;
        }
    JS, 10000);

    $page->assertNoJavaScriptErrors();
});
