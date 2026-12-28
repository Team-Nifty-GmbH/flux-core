<?php

namespace FluxErp\Observers;

use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\MediaCollections\Models\Observers\MediaObserver as BaseMediaObserver;

class MediaObserver extends BaseMediaObserver
{
    public function created(Media $media): void
    {
        $media->getConnection()->afterRollBack(fn () => app(Filesystem::class)->removeAllFiles($media));
    }

    public function deleted(Media $media): void
    {
        // A rolled back deletion keeps the record, so its files have to stay until the commit
        $media->getConnection()->afterCommit(fn () => parent::deleted($media));
    }
}
