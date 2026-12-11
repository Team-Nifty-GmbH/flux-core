<div
    class="flex h-full w-full gap-4 p-4"
    x-data="{
        loadedAt: Date.now(),
        now: Date.now(),
        timer: null,
        init() {
            $wire.$watch(
                'loadedAt',
                () => (this.loadedAt = this.now = Date.now()),
            );
            this.timer = setInterval(() => (this.now = Date.now()), 1000);
        },
        destroy() {
            clearInterval(this.timer);
        },
        formatted() {
            const ms =
                $wire.workedMs +
                ($wire.isCounting ? this.now - this.loadedAt : 0);
            const seconds = Math.floor(ms / 1000);

            return [
                Math.floor(seconds / 3600),
                String(Math.floor(seconds / 60) % 60).padStart(2, '0'),
                String(seconds % 60).padStart(2, '0'),
            ].join(':');
        },
    }"
>
    <div class="flex flex-col justify-center">
        <x-icon
            name="clock"
            class="h-10 w-10"
            x-bind:class="
                $wire.isPaused ? 'text-amber-500' : 'text-primary-500'
            "
        />
    </div>
    <div class="flex w-full grow flex-col justify-center gap-1 overflow-hidden">
        <h2
            class="truncate text-lg font-semibold text-gray-700 dark:text-gray-400"
        >
            {{ __('Worked Time Today') }}
        </h2>
        <div
            class="truncate text-2xl font-bold whitespace-nowrap text-gray-900 tabular-nums dark:text-gray-100"
            x-text="formatted()"
        ></div>
        <div
            class="truncate text-sm whitespace-nowrap text-gray-600 dark:text-gray-400"
        >
            <span
                x-cloak
                x-show="$wire.isPaused"
                class="font-medium text-amber-600 dark:text-amber-400"
            >
                {{ __('Paused') }}
            </span>
            <span
                x-cloak
                x-show="!$wire.isPaused && $wire.startedAt && !$wire.endedAt"
                x-text="@js(__('Since :time')).replace(':time', $wire.startedAt)"
            ></span>
            <span
                x-cloak
                x-show="$wire.endedAt"
                x-text="
                    @js(__('Clocked out at :time')).replace(':time', $wire.endedAt)
                "
            ></span>
            <span x-cloak x-show="!$wire.startedAt">
                {{ __('Not clocked in today') }}
            </span>
        </div>
    </div>
</div>
