<div class="flex h-full flex-col gap-4 p-4">
    <div>
        <h2
            class="truncate text-lg font-semibold text-gray-700 dark:text-gray-400"
        >
            {{ __('Favorites') }}
        </h2>
        <hr class="mt-2" />
    </div>
    <div class="flex-1 overflow-auto">
        @forelse ($favorites as $favorite)
            <a
                wire:key="favorite-{{ $favorite->getKey() }}"
                wire:navigate
                href="{{ $favorite->url }}"
                class="flex items-center gap-2 rounded-md p-2 text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-300 dark:hover:bg-gray-800"
            >
                <x-icon
                    name="star"
                    variant="solid"
                    class="h-4 w-4 flex-none fill-amber-400"
                />
                <span class="truncate">{{ $favorite->name }}</span>
            </a>
        @empty
            <div class="p-4 text-center text-sm text-gray-400">
                {{ __('No favorites yet. Add pages under Favorites in the menu.') }}
            </div>
        @endforelse
    </div>
</div>
