<?php

namespace FluxErp\Livewire\Mobile;

use FluxErp\Contracts\HandlesSharedFiles;
use FluxErp\Support\ShareTarget\SharedFileActions;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Spatie\Permission\Exceptions\UnauthorizedException;
use TallStackUi\Traits\Interactions;

class ShareTarget extends Component
{
    use Interactions;
    use WithFileUploads;

    /** @var TemporaryUploadedFile[] */
    public array $files = [];

    public function render(): View
    {
        return view('flux::livewire.mobile.share-target');
    }

    #[Computed]
    public function actions(): array
    {
        return SharedFileActions::forMimeTypes(
            array_map(
                fn (TemporaryUploadedFile $file): ?string => $file->getMimeType(),
                $this->files
            )
        );
    }

    #[Renderless]
    public function executeAction(string $action): void
    {
        if (! is_a($action, HandlesSharedFiles::class, true) || ! $this->files) {
            $this->toast()
                ->error(__('Invalid action.'))
                ->send();

            return;
        }

        try {
            $redirect = app($action)->handleSharedFiles($this->files);
        } catch (ValidationException|UnauthorizedException $e) {
            exception_to_notifications($e, $this);

            return;
        }

        $this->dispatch(
            'share-target-completed',
            redirect: $redirect ?? route('dashboard', absolute: false)
        );
    }
}
