<x-mail::message :mail-footer="$mailFooter ?? null">
{!! data_get($mailMessageForm, 'html_body') !!}

@isset($subcopy)
<x-slot:subcopy>
{{ $subcopy }}
</x-slot:subcopy>
@endisset
</x-mail::message>
