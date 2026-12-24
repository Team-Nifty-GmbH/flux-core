@php
    $mailTenant ??= null;
    $logo = $mailTenant?->getFirstMedia('logo_small') ?? $mailTenant?->getFirstMedia('logo');
    $logoSize = $logo && file_exists($logo->getPath())
        ? rescue(fn () => getimagesize($logo->getPath()), false, false)
        : false;
    $logoScale = $logoSize ? min(1, 100 / max($logoSize[0], $logoSize[1], 1)) : null;
    $footerText = data_get($mailTenant, 'mail_theme.footer_text');
@endphp
<x-mail::layout>
<x-slot:header>
<x-mail::header :url="$mailTenant?->website ?: config('app.url')">
@if ($logo)
<img
    @if ($logoScale)
        width="{{ round($logoSize[0] * $logoScale) }}"
        height="{{ round($logoSize[1] * $logoScale) }}"
    @endif
    style="max-height: 100px; max-width: 100px; width: auto; height: auto; @if($logo->mime_type === 'image/svg+xml') min-height: 60px @endif"
    alt="{{ $mailTenant->name }}"
    src="{{ $logo->getUrl() }}"
/>
@else
{{ $mailTenant?->name ?? config('app.name') }}
@endif
</x-mail::header>
</x-slot:header>

{!! $slot !!}

@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

<x-slot:footer>
<x-mail::footer>
@if (filled($footerText))
{!! nl2br(e($footerText)) !!}

@endif
{{-- A package may hand in $mailFooter (plain text, e.g. via a view composer) --}}
@if (filled($mailFooter ?? null))
{!! implode('<br>', array_map('e', preg_split('/\R/', trim($mailFooter)))) !!}
@else
© {{ date('Y') }} {{ $mailTenant?->name ?? config('app.name') }}. {{ __('All rights reserved.') }}
@endif
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
