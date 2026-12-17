<x-mail::message>
    {{ __('You have been invited to :app. Set your password to sign in.', ['app' => config('app.name')]) }}
    <x-mail::button :$url>
        {{ __('Set password') }}
    </x-mail::button>
    {{ __('The link is valid for seven days and can only be used once.') }}
</x-mail::message>
