# What text templates may contain

Email templates, payment reminder texts, header and footer texts of order types, the description of payment types, footer texts of VAT rates and the cancellation text are filled with the values of the record when a mail is sent or a document is printed.

## What works

- Variables from the editor, such as the order number.
- Fields of the record and of the records linked to it: `{{ $order->addressInvoice->firstname }}`.
- Formatting dates and numbers: `{{ $order->invoice_date->format('d.m.Y') }}`, `{{ number_format($order->total_gross_price, 2, ',', '.') }}`, `{{ format_money(...) }}`.
- Conditions and loops: `@if($order->invoice_number) ... @else ... @endif`, `@foreach(...) ... @endforeach`.
- The signed in user: `{{ auth()->user()?->name }}`.

## What does not work

PHP blocks (`@php`, `<?php`), included views and components, creating objects, `config()`, `@lang` (use `{{ __('...') }}`), `function` blocks (use `fn`), and every function that is not released for templates. A template with such parts is not filled. When it is applied in the mail dialog, a message names the part in question.

If your company needs another function in templates, it can be enabled for your installation. Ask your contact for it.
