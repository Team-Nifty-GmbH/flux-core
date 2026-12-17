<x-mail::message>
{!! data_get($mailMessageForm, 'html_body') !!}

@isset($subcopy)
<x-slot:subcopy>
{{ $subcopy }}
</x-slot:subcopy>
@endisset
</x-mail::message>
