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
    public const XML_NAMESPACE = 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.09';

    // ISO 4217 minor units that differ from 2
    public const MINOR_UNITS = [
        'JPY' => 0, 'KRW' => 0, 'CLP' => 0, 'ISK' => 0, 'VND' => 0, 'XOF' => 0, 'XAF' => 0,
        'KWD' => 3, 'BHD' => 3, 'OMR' => 3, 'JOD' => 3, 'TND' => 3, 'LYD' => 3, 'IQD' => 3,
    ];

    protected DOMDocument $dom;

    public static function make(PaymentRun $paymentRun): string
    {
        return (new static())->build($paymentRun);
    }

    public function build(PaymentRun $paymentRun): string
    {
        if (! $paymentRun->exported_at) {
            throw new RuntimeException(
                __('Payment run :id has no export date, set it before building the file.', ['id' => $paymentRun->getKey()])
            );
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

        // MsgId 30 chars, PmtInfId MsgId + '-' + currency = 34, both Max35Text
        $msgId = 'FT' . substr(str_replace('-', '', $paymentRun->uuid), 0, 28);
        $debtor = $paymentRun->bankConnection;
        $debtorName = $this->text($debtor?->account_holder ?: $debtor?->name, 140);
        $debtorIban = strtoupper(str_replace(' ', '', (string) $debtor?->iban));
        if (! $debtorName || ! $debtorIban) {
            throw new RuntimeException(
                __('Payment run :id: the debtor bank connection needs a name and an IBAN.', ['id' => $paymentRun->getKey()])
            );
        }

        $groupTotal = 0;
        $groupDecimals = 0;
        foreach ($batches as $currency => $batch) {
            $groupTotal += $this->sumMillis($batch, $currency);
            $groupDecimals = max($groupDecimals, $this->decimals($currency));
        }
        $executionDate = ($paymentRun->instructed_execution_date ?? $paymentRun->exported_at)->format('Y-m-d');

        $this->dom = new DOMDocument('1.0', 'UTF-8');
        $this->dom->formatOutput = true;
        $document = $this->dom->createElementNS(static::XML_NAMESPACE, 'Document');
        $this->dom->appendChild($document);
        $root = $this->add($document, 'CstmrCdtTrfInitn');

        $groupHeader = $this->add($root, 'GrpHdr');
        $this->add($groupHeader, 'MsgId', $msgId);
        $this->add($groupHeader, 'CreDtTm', $paymentRun->exported_at->toIso8601String());
        $this->add($groupHeader, 'NbOfTxs', (string) $orders->count());
        $this->add($groupHeader, 'CtrlSum', number_format($groupTotal / 1000, $groupDecimals, '.', ''));
        $this->add($this->add($groupHeader, 'InitgPty'), 'Nm', $debtorName);

        foreach ($batches as $currency => $batch) {
            $paymentInfo = $this->add($root, 'PmtInf');
            $this->add($paymentInfo, 'PmtInfId', $msgId . '-' . $currency);
            $this->add($paymentInfo, 'PmtMtd', 'TRF');
            $this->add($paymentInfo, 'BtchBookg', 'false');
            $this->add($paymentInfo, 'NbOfTxs', (string) $batch->count());
            $this->add(
                $paymentInfo,
                'CtrlSum',
                number_format($this->sumMillis($batch, $currency) / 1000, $this->decimals($currency), '.', '')
            );
            $this->add($this->add($paymentInfo, 'ReqdExctnDt'), 'Dt', $executionDate);
            $this->add($this->add($paymentInfo, 'Dbtr'), 'Nm', $debtorName);
            $this->add($this->add($this->add($paymentInfo, 'DbtrAcct'), 'Id'), 'IBAN', $debtorIban);

            $debtorAgent = $this->add($this->add($paymentInfo, 'DbtrAgt'), 'FinInstnId');
            $this->bic($debtor->bic)
                ? $this->add($debtorAgent, 'BICFI', $this->bic($debtor->bic))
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
        $creditorName = $this->text($payee['account_holder'] ?: ($address?->name ?: $address?->company), 140);
        $iban = strtoupper(str_replace(' ', '', (string) $payee['iban']));
        $accountNumber = $this->text($payee['account_number'], 34);
        if (! $creditorName || (! $iban && ! $accountNumber)) {
            throw new RuntimeException(
                __('Invoice :invoice_number: the payee needs a name and an IBAN or account number.', [
                    'invoice_number' => $order->invoice_number ?? $order->getKey(),
                ])
            );
        }

        $transaction = $this->add($paymentInfo, 'CdtTrfTxInf');
        $this->add(
            $this->add($transaction, 'PmtId'),
            'EndToEndId',
            $this->text($order->invoice_number, 35) ?: 'NOTPROVIDED'
        );
        $this->add($this->add($transaction, 'Amt'), 'InstdAmt', $this->amount($order->pivot->amount, $currency))
            ->setAttribute('Ccy', $currency);
        $this->add($transaction, 'ChrgBr', 'SHAR');

        $clearingCode = $payee['bank_country_iso'] && $payee['bank_code']
            ? Sepa::clearingSystemCode($payee['bank_country_iso'])
            : null;
        $bic = $this->bic($payee['bic']);
        if ($bic || $clearingCode) {
            $agent = $this->add($this->add($transaction, 'CdtrAgt'), 'FinInstnId');
            $this->add($agent, 'BICFI', $bic);

            if ($clearingCode) {
                $member = $this->add($agent, 'ClrSysMmbId');
                $this->add($this->add($member, 'ClrSysId'), 'Cd', $clearingCode);
                $this->add($member, 'MmbId', $payee['bank_code']);
            }
        }

        $creditor = $this->add($transaction, 'Cdtr');
        $this->add($creditor, 'Nm', $creditorName);

        $town = $this->text($address?->city, 35);
        // Without an address country, the bank country is the best guess and keeps the town in the file
        $country = $address?->country?->iso_alpha2
            ?: ($payee['bank_country_iso'] ?: ($iban ? substr($iban, 0, 2) : null));
        // DK requires TwnNm and Ctry once PstlAdr is given
        if ($town && $country) {
            $postalAddress = $this->add($creditor, 'PstlAdr');
            $this->add($postalAddress, 'StrtNm', $this->text($address->street, 70));
            $this->add($postalAddress, 'PstCd', $this->text($address->zip, 16));
            $this->add($postalAddress, 'TwnNm', $town);
            $this->add($postalAddress, 'Ctry', strtoupper($country));
        }

        $account = $this->add($this->add($transaction, 'CdtrAcct'), 'Id');
        $iban
            ? $this->add($account, 'IBAN', $iban)
            : $this->add($this->add($account, 'Othr'), 'Id', $accountNumber);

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

        $element = $this->dom->createElementNS(static::XML_NAMESPACE, $name);
        if (! is_null($value)) {
            $element->appendChild($this->dom->createTextNode($value));
        }

        return $parent->appendChild($element);
    }

    protected function amount(mixed $amount, string $currency): string
    {
        $decimals = $this->decimals($currency);

        return number_format(round(abs((float) $amount), $decimals), $decimals, '.', '');
    }

    protected function bic(?string $bic): string
    {
        return strtoupper(trim((string) $bic));
    }

    protected function decimals(string $currency): int
    {
        return static::MINOR_UNITS[$currency] ?? 2;
    }

    protected function sumMillis(iterable $orders, string $currency): int
    {
        // Sum in thousandths of the rounded amounts to avoid float drift
        $total = 0;
        foreach ($orders as $order) {
            $total += (int) round((float) $this->amount($order->pivot->amount, $currency) * 1000);
        }

        return $total;
    }

    protected function text(?string $value, int $length): string
    {
        // Anlage 3: no umlauts or ß (submit as AE, OE, UE, ss), restricted to the SWIFT character set
        $value = Str::ascii((string) $value, 'de');
        $value = preg_replace('/[^A-Za-z0-9\/\-?:().,\'+ ]+/', ' ', $value);
        // No leading '/' or '-' and no '//' (SWIFT field rules)
        $value = ltrim(preg_replace(['/\s+/', '#/{2,}#'], [' ', '/'], $value), ' /-');

        return trim(mb_substr($value, 0, $length));
    }
}
