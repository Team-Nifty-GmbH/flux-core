<?php

namespace FluxErp\Jobs;

use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\Conversions\Jobs\PerformConversionsJob as BasePerformConversionsJob;
use Spatie\MediaLibrary\MediaCollections\Filesystem;

class PerformConversionsJob extends BasePerformConversionsJob
{
    public function handle(FileManipulator $fileManipulator): bool
    {
        try {
            return parent::handle($fileManipulator);
        } finally {
            // The media may have been deleted in the meantime, the lock waits for a deletion
            // that is not committed yet
            $media = $this->media->newQueryWithoutScopes()
                ->whereKey($this->media->getKey())
                ->lockForUpdate()
                ->first(['id']);

            if (is_null($media)) {
                app(Filesystem::class)->removeAllFiles($this->media);
            }
        }
    }
}
