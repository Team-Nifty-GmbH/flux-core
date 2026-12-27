<div class="flex flex-col gap-4">
    @if ($mediaAwaitingMove)
        <x-alert color="amber" light>
            {{
                __(
                    ':count existing files are not in the private storage yet. Back up the files, then run :command.',
                    [
                        'count' => $mediaAwaitingMove,
                        'command' => 'php artisan flux:move-media-to-private-disk --enable',
                    ]
                )
            }}
        </x-alert>
    @endif

    @include('flux::livewire.support.settings-component')
</div>
