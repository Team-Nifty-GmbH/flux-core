<div>
    <x-modal
        id="employee-change-request-decision-modal"
        :title="__('Change Request')"
        size="3xl"
        x-on:close="$wire.resetChangeRequest()"
    >
        <div class="space-y-6">
            <div
                class="divide-y divide-gray-200 rounded-lg border border-gray-200 dark:divide-gray-700 dark:border-gray-700"
            >
                <div
                    class="grid grid-cols-3 gap-4 bg-gray-50 px-4 py-2 text-xs font-medium tracking-wide text-gray-500 uppercase dark:bg-gray-800 dark:text-gray-400"
                >
                    <span>{{ __('Field') }}</span>
                    <span>{{ __('Current value') }}</span>
                    <span>{{ __('Proposed value') }}</span>
                </div>
                <template
                    x-for="change in $wire.changeRequest.changes ?? []"
                    x-bind:key="change.label"
                >
                    <div class="grid grid-cols-3 gap-4 px-4 py-3 text-sm">
                        <span
                            class="font-medium text-gray-900 dark:text-gray-100"
                            x-text="change.label"
                        ></span>
                        <span
                            class="break-words text-gray-500 dark:text-gray-400"
                            x-bind:class="
                                $wire.changeRequest.state === 'pending' &&
                                'line-through'
                            "
                            x-text="change.current ?? '-'"
                        ></span>
                        <span
                            class="font-medium break-words text-gray-900 dark:text-gray-100"
                            x-text="change.proposed ?? '-'"
                        ></span>
                    </div>
                </template>
            </div>
            <div x-cloak x-show="$wire.changeRequest.state === 'pending'">
                <x-textarea
                    :label="__('Comment')"
                    wire:model="comment"
                    rows="3"
                />
            </div>
            <p
                x-cloak
                x-show="
                    $wire.changeRequest.state !== 'pending' && $wire.comment
                "
                class="text-sm text-gray-600 dark:text-gray-300"
                x-text="$wire.comment"
            ></p>
        </div>
        <x-slot:footer>
            <x-button
                :text="__('Close')"
                color="secondary"
                flat
                x-on:click="
                    $tsui.close.modal('employee-change-request-decision-modal')
                "
            />
            <div
                x-cloak
                x-show="$wire.changeRequest.state === 'pending'"
                class="flex gap-2"
            >
                <x-button
                    :text="__('Reject')"
                    color="red"
                    loading="reject"
                    wire:click="reject()"
                />
                <x-button
                    :text="__('Approve')"
                    color="emerald"
                    loading="approve"
                    wire:click="approve()"
                    wire:flux-confirm.type.warning="{{ __('Apply the proposed values to the employee?') }}"
                />
            </div>
        </x-slot:footer>
    </x-modal>
</div>
