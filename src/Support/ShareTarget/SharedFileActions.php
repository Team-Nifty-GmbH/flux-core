<?php

namespace FluxErp\Support\ShareTarget;

use FluxErp\Contracts\HandlesSharedFiles;
use FluxErp\Facades\Action;

class SharedFileActions
{
    /**
     * The actions the current user may run on shared files. An action that cannot
     * handle these files stays in the list, disabled.
     *
     * @param  array<int, string|null>  $mimeTypes
     * @return array<int, array{class: class-string, name: string, label: string, icon: string, enabled: bool}>
     */
    public static function forMimeTypes(array $mimeTypes): array
    {
        return Action::all()
            ->pluck('class')
            ->filter(fn (string $action): bool => is_a($action, HandlesSharedFiles::class, true)
                && $action::canPerformAction(false))
            ->map(fn (string $action): array => [
                'class' => $action,
                'name' => $action::name(),
                'label' => $action::label(),
                'icon' => $action::icon(),
                'enabled' => $mimeTypes
                    && (count($mimeTypes) === 1 || $action::supportsMultiple())
                    && collect($mimeTypes)->every(fn (?string $mimeType): bool => $action::accepts($mimeType)),
            ])
            ->values()
            ->all();
    }
}
