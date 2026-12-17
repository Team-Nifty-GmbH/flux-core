<?php

use FluxErp\Enums\PaymentRunTypeEnum;
use FluxErp\Models\Address;
use FluxErp\Models\BankConnection;
use FluxErp\Models\Contact;
use FluxErp\Models\Country;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\OrderType;
use FluxErp\Models\PaymentRun;
use FluxErp\Models\PaymentType;
use FluxErp\Models\PriceList;
use FluxErp\Support\Banking\ForeignTransferPain001;

beforeEach(function (): void {
    $country = fn (string $iso) => Country::query()->where('iso_alpha2', $iso)->first()
        ?? Country::factory()->create([
            'iso_alpha2' => $iso,
            'language_id' => $this->defaultLanguage->getKey(),
            'currency_id' => Currency::default()->getKey(),
        ]);
    $currency = fn (string $iso) => Currency::query()->where('iso', $iso)->first()
        ?? Currency::factory()->create(['iso' => $iso]);

    $this->us = $country('US');
    $this->au = $country('AU');
    $usd = $currency('USD');
    $aud = $currency('AUD');
    $orderType = OrderType::factory()->create();

    $makeOrder = function (array $attributes, array $addressAttributes) use ($orderType): Order {
        $contact = Contact::factory()->create();
        $address = Address::factory()->create(array_merge(
            ['contact_id' => $contact->getKey()],
            $addressAttributes
        ));
        $contact->update(['invoice_address_id' => $address->getKey()]);

        return Order::factory()->create(array_merge([
            'tenant_id' => $this->dbTenant->getKey(),
            'contact_id' => $contact->getKey(),
            'address_invoice_id' => $address->getKey(),
            'address_delivery_id' => $address->getKey(),
            'order_type_id' => $orderType->getKey(),
            'price_list_id' => PriceList::default()->getKey(),
            'payment_type_id' => PaymentType::default()->getKey(),
            'contact_bank_connection_id' => null,
            'iban' => null,
        ], $attributes));
    };

    $this->usOrder = $makeOrder([
        'currency_id' => $usd->getKey(),
        'invoice_number' => 'RE-US-1',
        'invoice_date' => '2026-11-20',
        'account_number' => '123456789',
        'bank_code' => '021000021',
        'bank_country_id' => $this->us->getKey(),
        'bic' => 'CHASUS33',
        'account_holder' => 'Jane Doe & Sons',
    ], [
        'company' => 'Doe Inc',
        'street' => '1 Main Street',
        'zip' => '10001',
        'city' => 'New York',
        'country_id' => $this->us->getKey(),
    ]);

    $this->ibanOrder = $makeOrder([
        'currency_id' => $usd->getKey(),
        'invoice_number' => 'RE-AE-1',
        'invoice_date' => '2026-11-21',
        'iban' => 'AE070331234567890123456',
        'bic' => 'BOMLAEAD',
        'account_holder' => 'Müller Trading',
    ], [
        'company' => 'Müller Trading',
        'street' => null,
        'zip' => null,
        'city' => 'Dubai',
        'country_id' => null,
    ]);

    $this->auOrder = $makeOrder([
        'currency_id' => $aud->getKey(),
        'invoice_number' => 'RE-AU-1',
        'invoice_date' => '2026-11-22',
        'account_number' => '12345678',
        'bank_code' => '062000',
        'bank_country_id' => $this->au->getKey(),
        'bic' => 'CTBAAU2S',
        'account_holder' => null,
    ], [
        'company' => 'Kangaroo Pty',
        'street' => '5 George St',
        'zip' => '2000',
        'city' => 'Sydney',
        'country_id' => $this->au->getKey(),
    ]);

    $this->run = PaymentRun::query()->create([
        'bank_connection_id' => BankConnection::factory()->create([
            'account_holder' => 'Acme GmbH',
            'iban' => 'DE89370400440532013000',
            'bic' => 'COBADEFFXXX',
        ])->getKey(),
        'payment_run_type_enum' => PaymentRunTypeEnum::ForeignTransfer,
        'instructed_execution_date' => '2026-12-03',
        'exported_at' => '2026-12-01 10:15:30',
    ]);
    $this->run->orders()->attach([
        $this->usOrder->getKey() => ['amount' => 100.5],
        $this->ibanOrder->getKey() => ['amount' => -20],
        $this->auOrder->getKey() => ['amount' => 300],
    ]);

    $this->xpath = function (string $xml): DOMXPath {
        $dom = new DOMDocument();
        expect($dom->loadXML($xml))->toBeTrue();
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('p', 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.09');

        return $xpath;
    };
});

test('builds one PmtInf per currency with correct totals', function (): void {
    $x = ($this->xpath)(ForeignTransferPain001::make($this->run));
    $uuid = str_replace('-', '', $this->run->uuid);

    expect($x->evaluate('string(/p:Document/p:CstmrCdtTrfInitn/p:GrpHdr/p:MsgId)'))
        ->toBe('FT' . substr($uuid, 0, 28))
        ->and($x->evaluate('string(//p:PmtInf[1]/p:PmtInfId)'))->toBe('FT' . substr($uuid, 0, 28) . '-AUD')
        ->and($x->evaluate('string(//p:GrpHdr/p:NbOfTxs)'))->toBe('3')
        ->and($x->evaluate('string(//p:GrpHdr/p:CtrlSum)'))->toBe('420.50')
        ->and($x->evaluate('string(//p:GrpHdr/p:InitgPty/p:Nm)'))->toBe('Acme GmbH')
        ->and($x->query('//p:PmtInf')->length)->toBe(2);

    $usd = '//p:PmtInf[p:CdtTrfTxInf/p:Amt/p:InstdAmt/@Ccy="USD"]';
    $aud = '//p:PmtInf[p:CdtTrfTxInf/p:Amt/p:InstdAmt/@Ccy="AUD"]';

    expect($x->evaluate("string($usd/p:NbOfTxs)"))->toBe('2')
        ->and($x->evaluate("string($usd/p:CtrlSum)"))->toBe('120.50')
        ->and($x->evaluate("string($usd/p:PmtMtd)"))->toBe('TRF')
        ->and($x->evaluate("string($usd/p:BtchBookg)"))->toBe('false')
        ->and($x->evaluate("string($usd/p:ReqdExctnDt/p:Dt)"))->toBe('2026-12-03')
        ->and($x->evaluate("string($usd/p:DbtrAcct/p:Id/p:IBAN)"))->toBe('DE89370400440532013000')
        ->and($x->evaluate("string($usd/p:DbtrAgt/p:FinInstnId/p:BICFI)"))->toBe('COBADEFFXXX')
        ->and($x->evaluate("string($aud/p:NbOfTxs)"))->toBe('1')
        ->and($x->evaluate("string($aud/p:CtrlSum)"))->toBe('300.00');
});

test('us creditor uses ABA clearing and account number', function (): void {
    $x = ($this->xpath)(ForeignTransferPain001::make($this->run));
    $tx = '//p:CdtTrfTxInf[p:PmtId/p:EndToEndId="RE-US-1"]';

    expect($x->evaluate("string($tx/p:Amt/p:InstdAmt)"))->toBe('100.50')
        ->and($x->evaluate("string($tx/p:ChrgBr)"))->toBe('SHAR')
        ->and($x->evaluate("string($tx/p:CdtrAgt/p:FinInstnId/p:BICFI)"))->toBe('CHASUS33')
        ->and($x->evaluate("string($tx/p:CdtrAgt/p:FinInstnId/p:ClrSysMmbId/p:ClrSysId/p:Cd)"))->toBe('USABA')
        ->and($x->evaluate("string($tx/p:CdtrAgt/p:FinInstnId/p:ClrSysMmbId/p:MmbId)"))->toBe('021000021')
        ->and($x->evaluate("string($tx/p:CdtrAcct/p:Id/p:Othr/p:Id)"))->toBe('123456789')
        ->and($x->query("$tx/p:CdtrAcct/p:Id/p:IBAN")->length)->toBe(0)
        ->and($x->evaluate("string($tx/p:Cdtr/p:Nm)"))->toBe('Jane Doe Sons')
        ->and($x->evaluate("string($tx/p:Cdtr/p:PstlAdr/p:StrtNm)"))->toBe('1 Main Street')
        ->and($x->evaluate("string($tx/p:Cdtr/p:PstlAdr/p:PstCd)"))->toBe('10001')
        ->and($x->evaluate("string($tx/p:Cdtr/p:PstlAdr/p:TwnNm)"))->toBe('New York')
        ->and($x->evaluate("string($tx/p:Cdtr/p:PstlAdr/p:Ctry)"))->toBe('US')
        ->and($x->evaluate("string($tx/p:RmtInf/p:Ustrd)"))
        ->toBe(__(':invoice_number dated :invoice_date', [
            'invoice_number' => 'RE-US-1',
            'invoice_date' => $this->usOrder->invoice_date->isoFormat('L'),
        ]));
});

test('au creditor uses BSB clearing and falls back to the address name', function (): void {
    $x = ($this->xpath)(ForeignTransferPain001::make($this->run));
    $tx = '//p:CdtTrfTxInf[p:PmtId/p:EndToEndId="RE-AU-1"]';

    expect($x->evaluate("string($tx/p:CdtrAgt/p:FinInstnId/p:ClrSysMmbId/p:ClrSysId/p:Cd)"))->toBe('AUBSB')
        ->and($x->evaluate("string($tx/p:CdtrAgt/p:FinInstnId/p:ClrSysMmbId/p:MmbId)"))->toBe('062000')
        ->and($x->evaluate("string($tx/p:CdtrAcct/p:Id/p:Othr/p:Id)"))->toBe('12345678')
        ->and($x->evaluate("string($tx/p:Cdtr/p:Nm)"))->not->toBeEmpty();
});

test('iban creditor uses IBAN, absolute amount, no clearing and transliterated name', function (): void {
    $x = ($this->xpath)(ForeignTransferPain001::make($this->run));
    $tx = '//p:CdtTrfTxInf[p:PmtId/p:EndToEndId="RE-AE-1"]';

    expect($x->evaluate("string($tx/p:CdtrAcct/p:Id/p:IBAN)"))->toBe('AE070331234567890123456')
        ->and($x->evaluate("string($tx/p:Amt/p:InstdAmt)"))->toBe('20.00')
        ->and($x->query("$tx/p:CdtrAgt/p:FinInstnId/p:ClrSysMmbId")->length)->toBe(0)
        ->and($x->evaluate("string($tx/p:Cdtr/p:Nm)"))->toBe('Mueller Trading')
        // no address country: the IBAN country keeps the town in the file
        ->and($x->evaluate("string($tx/p:Cdtr/p:PstlAdr/p:Ctry)"))->toBe('AE')
        ->and($x->evaluate("string($tx/p:Cdtr/p:PstlAdr/p:TwnNm)"))->toBe('Dubai')
        ->and($x->query("$tx/p:Cdtr/p:PstlAdr/p:StrtNm")->length)->toBe(0);
});

test('same run built twice gives identical output', function (): void {
    expect(ForeignTransferPain001::make($this->run))
        ->toBe(ForeignTransferPain001::make($this->run->fresh()));
});

test('execution date falls back to the export date', function (): void {
    $this->run->update(['instructed_execution_date' => null]);
    $x = ($this->xpath)(ForeignTransferPain001::make($this->run->fresh()));

    expect($x->evaluate('string(//p:PmtInf[1]/p:ReqdExctnDt/p:Dt)'))->toBe('2026-12-01')
        ->and($x->evaluate('string(//p:GrpHdr/p:CreDtTm)'))->toStartWith('2026-12-01T10:15:30');
});

test('throws without exported_at', function (): void {
    $this->run->update(['exported_at' => null]);

    ForeignTransferPain001::make($this->run->fresh());
})->throws(RuntimeException::class);

test('address without country falls back to the payee bank country', function (): void {
    Address::query()->whereKey($this->auOrder->address_invoice_id)->update(['country_id' => null]);
    $x = ($this->xpath)(ForeignTransferPain001::make($this->run));
    $tx = '//p:CdtTrfTxInf[p:PmtId/p:EndToEndId="RE-AU-1"]';

    expect($x->evaluate("string($tx/p:Cdtr/p:PstlAdr/p:Ctry)"))->toBe('AU')
        ->and($x->evaluate("string($tx/p:Cdtr/p:PstlAdr/p:TwnNm)"))->toBe('Sydney');
});

test('uses ISO 4217 minor units for amounts and control sums', function (): void {
    $jpy = Currency::query()->where('iso', 'JPY')->first() ?? Currency::factory()->create(['iso' => 'JPY']);
    $this->auOrder->update(['currency_id' => $jpy->getKey()]);
    $this->run->orders()->updateExistingPivot($this->auOrder->getKey(), ['amount' => 1234.6]);

    $x = ($this->xpath)(ForeignTransferPain001::make($this->run));
    $jpyBatch = '//p:PmtInf[p:CdtTrfTxInf/p:Amt/p:InstdAmt/@Ccy="JPY"]';

    expect($x->evaluate("string($jpyBatch/p:CdtTrfTxInf/p:Amt/p:InstdAmt)"))->toBe('1235')
        ->and($x->evaluate("string($jpyBatch/p:CtrlSum)"))->toBe('1235')
        ->and($x->evaluate('string(//p:GrpHdr/p:CtrlSum)'))->toBe('1355.50');
});

test('normalizes BICs and SWIFT text rules', function (): void {
    $this->usOrder->update(['bic' => ' chasus33 ', 'invoice_number' => '/RE//US-1']);
    $this->run->bankConnection->update(['bic' => 'cobadeffxxx ']);

    $x = ($this->xpath)(ForeignTransferPain001::make($this->run));
    $tx = '//p:CdtTrfTxInf[p:PmtId/p:EndToEndId="RE/US-1"]';

    expect($x->query($tx)->length)->toBe(1)
        ->and($x->evaluate("string($tx/p:CdtrAgt/p:FinInstnId/p:BICFI)"))->toBe('CHASUS33')
        ->and($x->evaluate("string($tx/p:RmtInf/p:Ustrd)"))->toStartWith('RE/US-1')
        ->and($x->evaluate('string(//p:PmtInf[1]/p:DbtrAgt/p:FinInstnId/p:BICFI)'))->toBe('COBADEFFXXX');
});

test('throws without debtor iban', function (): void {
    BankConnection::query()->whereKey($this->run->bank_connection_id)->update(['iban' => null]);

    ForeignTransferPain001::make($this->run->fresh());
})->throws(RuntimeException::class, 'Payment run');

test('throws without debtor name', function (): void {
    BankConnection::query()->whereKey($this->run->bank_connection_id)->update(['account_holder' => null, 'name' => '']);

    ForeignTransferPain001::make($this->run->fresh());
})->throws(RuntimeException::class, 'Payment run');

test('throws without creditor name', function (): void {
    $this->auOrder->update(['account_holder' => null]);
    Address::query()->whereKey($this->auOrder->address_invoice_id)->update(['name' => null, 'company' => null]);

    ForeignTransferPain001::make($this->run);
})->throws(RuntimeException::class, 'Invoice RE-AU-1');

test('throws without creditor account', function (): void {
    $this->auOrder->update(['account_number' => null, 'iban' => null]);

    ForeignTransferPain001::make($this->run);
})->throws(RuntimeException::class, 'Invoice RE-AU-1');

test('validates against the pain.001.001.09 schema for a USD, AUD and JPY run', function (): void {
    $jpy = Currency::query()->where('iso', 'JPY')->first() ?? Currency::factory()->create(['iso' => 'JPY']);
    $jpyOrder = $this->auOrder->replicate(['uuid', 'order_number']);
    $jpyOrder->fill(['currency_id' => $jpy->getKey(), 'invoice_number' => 'RE-JP-1'])->save();
    $this->run->orders()->attach($jpyOrder->getKey(), ['amount' => 1234.6]);

    $dom = new DOMDocument();
    $dom->loadXML(ForeignTransferPain001::make($this->run));
    libxml_use_internal_errors(true);
    $valid = $dom->schemaValidate(__DIR__ . '/../../Fixtures/Xsd/pain.001.001.09.xsd');
    $errors = collect(libxml_get_errors())->map(fn (LibXMLError $error): string => trim($error->message))->all();
    libxml_clear_errors();

    expect($errors)->toBe([])
        ->and($valid)->toBeTrue()
        ->and(strlen($dom->getElementsByTagName('PmtInfId')->item(0)->textContent))->toBeLessThanOrEqual(35);
});

test('exception messages are translated', function (): void {
    app()->setLocale('de');
    $this->auOrder->update(['account_number' => null, 'iban' => null]);

    ForeignTransferPain001::make($this->run);
})->throws(RuntimeException::class, 'Rechnung RE-AU-1: Der Zahlungsempfänger braucht');
