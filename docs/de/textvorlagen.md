# Was in Textvorlagen stehen darf

Mailvorlagen, Mahntexte, Kopf und Fußtexte der Auftragsarten, die Beschreibung der Zahlungsarten, Fußtexte der Steuersätze und der Kündigungstext füllen sich beim Versand oder Druck mit den Werten des Datensatzes.

## Das geht

- Variablen aus dem Editor, zum Beispiel die Auftragsnummer.
- Felder des Datensatzes und seiner Verknüpfungen: `{{ $order->addressInvoice->firstname }}`.
- Datum und Zahl formatieren: `{{ $order->invoice_date->format('d.m.Y') }}`, `{{ number_format($order->total_gross_price, 2, ',', '.') }}`, `{{ format_money(...) }}`.
- Bedingungen und Schleifen: `@if($order->invoice_number) ... @else ... @endif`, `@foreach(...) ... @endforeach`.
- Den angemeldeten Benutzer: `{{ auth()->user()?->name }}`.

## Das geht nicht

PHP Blöcke (`@php`, `<?php`), eingebundene Ansichten und Komponenten, das Anlegen von Objekten, `config()`, `@lang` (stattdessen `{{ __('...') }}`), `function` Blöcke (stattdessen `fn`) und alle Funktionen, die nicht für Vorlagen freigegeben sind. Eine Vorlage mit solchen Teilen wird nicht ausgefüllt. Beim Anwenden im Maildialog erscheint eine Meldung, die den betroffenen Teil nennt.

Braucht Ihr Betrieb eine weitere Funktion in Vorlagen, kann sie in Ihrer Installation freigeschaltet werden. Sprechen Sie dazu Ihren Betreuer an.
