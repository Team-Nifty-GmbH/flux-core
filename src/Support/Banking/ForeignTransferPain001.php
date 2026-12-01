<?php

namespace FluxErp\Support\Banking;

use DOMDocument;
use DOMElement;
use FluxErp\Models\Currency;
use FluxErp\Models\Order;
use FluxErp\Models\PaymentRun;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * DK "Auslandszahlungsverkehr im pain.001 Format" (DFÜ-Abkommen Anlage 3, chapter 3.1, version 3.9)
 * built on pain.001.001.09.
 */
class ForeignTransferPain001
{
    public const NAMESPACE = 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.09';

    protected DOMDocument $dom;

    public static function make(PaymentRun $paymentRun): string
    {
        return (new static())->build($paymentRun);
    }

    public function build(PaymentRun $paymentRun): string
    {
        if (! $paymentRun->exported_at) {
            throw new RuntimeException('Payment run ' . $paymentRun->getKey() . ' has no exported_at, set it before building the file.');
        }

        $orders = $paymentRun->orders()
            ->withPivot('amount')
            ->with([
                'currency:id,iso',
                'bankCountry:id,iso_alpha2',
                'contactBankConnection.bankCountry:id,iso_alpha2',
                'contact.invoiceAddress.country:id,iso_alpha2',
                'addressInvoice.country:id,iso_alpha2',
            ])
            ->orderBy('orders.id')
            ->get();

        $defaultCurrency = resolve_static(Currency::class, 'default')?->iso ?? 'EUR';
        $batches = $orders
            ->groupBy(fn (Order $order): string => strtoupper($order->currency?->iso ?? $defaultCurrency))
            ->sortKeys();

        $msgId = 'FT' . substr(str_replace('-', '', $paymentRun->uuid), 0, 33);
        $debtor = $paymentRun->bankConnection;
        $debtorName = $this->text($debtor?->account_holder ?: $debtor?->name, 140);
        $executionDate = ($paymentRun->instructed_execution_date ?? $paymentRun->exported_at)->format('Y-m-d');

        $this->dom = new DOMDocument('1.0', 'UTF-8');
        $this->dom->formatOutput = true;
        $document = $this->dom->createElementNS(static::NAMESPACE, 'Document');
        $this->dom->appendChild($document);
        $root = $this->add($document, 'CstmrCdtTrfInitn');

        $groupHeader = $this->add($root, 'GrpHdr');
        $this->add($groupHeader, 'MsgId', $msgId);
        $this->add($groupHeader, 'CreDtTm', $paymentRun->exported_at->toIso8601String());
        $this->add($groupHeader, 'NbOfTxs', (string) $orders->count());
        $this->add($groupHeader, 'CtrlSum', $this->sum($orders));
        $this->add($this->add($groupHeader, 'InitgPty'), 'Nm', $debtorName);

        foreach ($batches as $currency => $batch) {
            $paymentInfo = $this->add($root, 'PmtInf');
            $this->add($paymentInfo, 'PmtInfId', $msgId . '-' . $currency);
            $this->add($paymentInfo, 'PmtMtd', 'TRF');
            $this->add($paymentInfo, 'BtchBookg', 'false');
            $this->add($paymentInfo, 'NbOfTxs', (string) $batch->count());
            $this->add($paymentInfo, 'CtrlSum', $this->sum($batch));
            $this->add($this->add($paymentInfo, 'ReqdExctnDt'), 'Dt', $executionDate);
            $this->add($this->add($paymentInfo, 'Dbtr'), 'Nm', $debtorName);
            $this->add($this->add($this->add($paymentInfo, 'DbtrAcct'), 'Id'), 'IBAN', $debtor?->iban);

            $debtorAgent = $this->add($this->add($paymentInfo, 'DbtrAgt'), 'FinInstnId');
            $debtor?->bic
                ? $this->add($debtorAgent, 'BICFI', $debtor->bic)
                : $this->add($this->add($debtorAgent, 'Othr'), 'Id', 'NOTPROVIDED');

            foreach ($batch as $order) {
                $this->addTransaction($paymentInfo, $order, $currency);
            }
        }

        return $this->dom->saveXML();
    }

    protected function addTransaction(DOMElement $paymentInfo, Order $order, string $currency): void
    {
        $payee = $order->payeeBankDetails();
        $address = $order->contact?->invoiceAddress ?? $order->addressInvoice;

        $transaction = $this->add($paymentInfo, 'CdtTrfTxInf');
        $this->add(
            $this->add($transaction, 'PmtId'),
            'EndToEndId',
            $this->text($order->invoice_number, 35) ?: 'NOTPROVIDED'
        );
        $this->add($this->add($transaction, 'Amt'), 'InstdAmt', $this->amount($order->pivot->amount))
            ->setAttribute('Ccy', $currency);
        $this->add($transaction, 'ChrgBr', 'SHAR');

        $clearingCode = $payee['bank_country_iso'] && $payee['bank_code']
            ? Sepa::clearingSystemCode($payee['bank_country_iso'])
            : null;
        if ($payee['bic'] || $clearingCode) {
            $agent = $this->add($this->add($transaction, 'CdtrAgt'), 'FinInstnId');
            $this->add($agent, 'BICFI', $payee['bic']);

            if ($clearingCode) {
                $member = $this->add($agent, 'ClrSysMmbId');
                $this->add($this->add($member, 'ClrSysId'), 'Cd', $clearingCode);
                $this->add($member, 'MmbId', $payee['bank_code']);
            }
        }

        $creditor = $this->add($transaction, 'Cdtr');
        $this->add(
            $creditor,
            'Nm',
            $this->text($payee['account_holder'] ?: ($address?->name ?: $address?->company), 140)
        );

        $town = $this->text($address?->city, 35);
        $country = $address?->country?->iso_alpha2;
        // DK requires TwnNm and Ctry once PstlAdr is given
        if ($town && $country) {
            $postalAddress = $this->add($creditor, 'PstlAdr');
            $this->add($postalAddress, 'StrtNm', $this->text($address->street, 70));
            $this->add($postalAddress, 'PstCd', $this->text($address->zip, 16));
            $this->add($postalAddress, 'TwnNm', $town);
            $this->add($postalAddress, 'Ctry', strtoupper($country));
        }

        $account = $this->add($this->add($transaction, 'CdtrAcct'), 'Id');
        $payee['iban']
            ? $this->add($account, 'IBAN', strtoupper(str_replace(' ', '', $payee['iban'])))
            : $this->add($this->add($account, 'Othr'), 'Id', $this->text($payee['account_number'], 34));

        $this->add(
            $this->add($transaction, 'RmtInf'),
            'Ustrd',
            $this->text(
                __(':invoice_number dated :invoice_date', [
                    'invoice_number' => $order->invoice_number,
                    'invoice_date' => $order->invoice_date?->isoFormat('L'),
                ]),
                140
            )
        );
    }

    protected function add(DOMElement $parent, string $name, ?string $value = null): ?DOMElement
    {
        // Leaf elements without a value are left out
        if (func_num_args() === 3 && blank($value)) {
            return null;
        }

        $element = $this->dom->createElementNS(static::NAMESPACE, $name);
        if (! is_null($value)) {
            $element->appendChild($this->dom->createTextNode($value));
        }

        return $parent->appendChild($element);
    }

    protected function amount(mixed $amount): string
    {
        return number_format(abs((float) $amount), 2, '.', '');
    }

    protected function sum(iterable $orders): string
    {
        // Sum in cents to avoid float drift
        $cents = 0;
        foreach ($orders as $order) {
            $cents += (int) round(abs((float) $order->pivot->amount) * 100);
        }

        return number_format($cents / 100, 2, '.', '');
    }

    protected function text(?string $value, int $length): string
    {
        // Anlage 3: no umlauts or ß (submit as AE, OE, UE, ss), restricted to the SWIFT character set
        $value = Str::ascii((string) $value, 'de');
        $value = preg_replace('/[^A-Za-z0-9\/\-?:().,\'+ ]+/', ' ', $value);

        return trim(mb_substr(trim(preg_replace('/\s+/', ' ', $value)), 0, $length));
    }
}
