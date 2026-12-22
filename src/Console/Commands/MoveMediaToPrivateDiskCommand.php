<?php

namespace FluxErp\Console\Commands;

use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;
use Throwable;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\warning;

class MoveMediaToPrivateDiskCommand extends Command
{
    protected $description = 'Move media that belongs on a private disk, including its conversions, away from the public disk.';

    protected $signature = 'flux:move-media-to-private-disk
        {--dry-run : Only count the media and files that would move}
        {--media=* : Only check these media ids}';

    protected int $fileCount = 0;

    protected int $mediaCount = 0;

    protected int $missingCount = 0;

    protected array $targetDisks = [];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $failedCount = 0;
        $this->fileCount = 0;
        $this->mediaCount = 0;
        $this->missingCount = 0;
        $this->targetDisks = [];

        resolve_static(Media::class, 'query')
            ->withoutGlobalScopes()
            ->when($this->option('media'), fn ($query, array $ids) => $query->whereKey($ids))
            ->chunkById(500, function (Collection $media) use ($dryRun, &$failedCount): void {
                foreach ($media as $item) {
                    try {
                        $this->moveMedia($item, $dryRun);
                    } catch (Throwable $e) {
                        error('Media ' . $item->getKey() . ': ' . $e->getMessage());
                        $failedCount++;
                    }
                }
            });

        info(($dryRun ? 'Media that would move: ' : 'Media moved: ') . $this->mediaCount);
        info(($dryRun ? 'Files that would move: ' : 'Files moved: ') . $this->fileCount);

        if ($this->missingCount) {
            warning('Media without an original file: ' . $this->missingCount);
        }

        if ($failedCount) {
            error('Media that could not be moved: ' . $failedCount);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    protected function copyFile(Filesystem $public, Filesystem $target, string $file): void
    {
        $stream = $public->readStream($file);

        try {
            if (! $stream || ! $target->writeStream($file, $stream)) {
                throw new RuntimeException('Could not copy ' . $file);
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if (
            $public->size($file) !== $target->size($file)
            || $this->hashFile($public, $file) !== $this->hashFile($target, $file)
        ) {
            throw new RuntimeException('The copy differs from ' . $file);
        }
    }

    protected function hashFile(Filesystem $disk, string $file): string
    {
        $stream = $disk->readStream($file);

        if (! $stream) {
            throw new RuntimeException('Could not read ' . $file);
        }

        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    protected function moveMedia(Media $media, bool $dryRun): void
    {
        $targetDisk = $this->targetDisk($media);

        if ($targetDisk === 'public') {
            return;
        }

        $public = Storage::disk('public');
        $paths = PathGeneratorFactory::create($media);
        $original = $media->getPathRelativeToRoot();
        $hasOriginal = $public->exists($original);
        $conversions = array_merge(
            $public->files($paths->getPathForConversions($media)),
            $public->files($paths->getPathForResponsiveImages($media)),
        );
        $files = $hasOriginal ? array_merge([$original], $conversions) : $conversions;

        if (! $hasOriginal && $media->disk === 'public') {
            $this->missingCount++;
        }

        if (! $files) {
            return;
        }

        if ($dryRun) {
            $this->mediaCount++;
            $this->fileCount += count($files);

            return;
        }

        $hasPublicOriginal = $hasOriginal && $media->disk === 'public';
        $hasPublicConversions = ($media->conversions_disk ?? $media->disk) === 'public';
        $target = Storage::disk($targetDisk);
        $copied = [];

        foreach ($files as $file) {
            $isCurrent = $file === $original ? $hasPublicOriginal : $hasPublicConversions;

            if (! $isCurrent && $target->exists($file)) {
                continue;
            }

            $this->copyFile($public, $target, $file);
            $copied[] = $file;
        }

        $attributes = array_filter([
            'disk' => $hasPublicOriginal ? $targetDisk : null,
            'conversions_disk' => $hasPublicConversions ? $targetDisk : null,
        ]);

        if ($attributes && ! $this->switchDisk($media, $attributes)) {
            $target->delete($copied);

            throw new RuntimeException('Changed while its files were copied');
        }

        if (! $public->delete($files)) {
            throw new RuntimeException('Could not delete the files on the public disk');
        }

        $this->mediaCount++;
        $this->fileCount += count($files);
    }

    protected function resolveTargetDisk(Media $media, bool $isFolder): string
    {
        $class = morphed_model($media->model_type);

        if (! $class || ! method_exists($class, 'storesMediaPrivately')) {
            return 'public';
        }

        $model = $isFolder
            ? resolve_static(MediaFolder::class, 'query')
                ->withTrashed()
                ->whereKey($media->model_id)
                ->first()
            : app($class);

        return $model?->storesMediaPrivately()
            ? $model->getMediaDiskName($media->collection_name)
            : 'public';
    }

    protected function switchDisk(Media $media, array $attributes): bool
    {
        return (bool) resolve_static(Media::class, 'query')
            ->withoutGlobalScopes()
            ->toBase()
            ->where('id', $media->getKey())
            ->where('disk', $media->disk)
            ->where('file_name', $media->file_name)
            ->update($attributes);
    }

    protected function targetDisk(Media $media): string
    {
        $isFolder = $media->model_type === morph_alias(MediaFolder::class);
        $key = implode('|', [
            $media->model_type,
            $isFolder ? $media->model_id : '',
            $media->collection_name,
        ]);

        $privateDisk = $this->targetDisks[$key] ??= $this->resolveTargetDisk($media, $isFolder);

        return $privateDisk !== 'public' && $media->disk !== 'public' ? $media->disk : $privateDisk;
    }
}
