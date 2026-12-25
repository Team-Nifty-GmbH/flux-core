<?php

namespace FluxErp\Console\Commands;

use FluxErp\Jobs\ArtisanJob;
use FluxErp\Models\Media;
use FluxErp\Models\MediaFolder;
use FluxErp\Settings\CoreSettings;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\LocalFilesystemAdapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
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
        {--media=* : Only check these media ids}
        {--after= : Only check media with a higher id}
        {--max-seconds= : Stop after this time and queue the rest}
        {--enable : Switch moving on for this installation and start}';

    protected int $fileCount = 0;

    protected int $mediaCount = 0;

    protected int $missingCount = 0;

    protected array $targetDisks = [];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $settings = app(CoreSettings::class);

        if (! $dryRun && $this->option('enable')) {
            $settings->move_media_to_private_disk = true;
            $settings->save();
        }

        if (! $dryRun && ! $settings->move_media_to_private_disk) {
            info('Moving media is switched off. Back up the files, then switch it on with --enable.');

            return self::SUCCESS;
        }

        $maxSeconds = $dryRun ? null : $this->option('max-seconds');
        $startedAt = microtime(true);
        $failedIds = [];
        $continueAfter = null;
        $this->fileCount = 0;
        $this->mediaCount = 0;
        $this->missingCount = 0;
        $this->targetDisks = [];

        resolve_static(Media::class, 'query')
            ->withoutGlobalScopes()
            ->when($this->option('media'), fn (Builder $query, array $ids) => $query->whereKey($ids))
            ->when(
                $this->option('after'),
                fn (Builder $query, string $id) => $query->where('id', '>', $id)
            )
            ->chunkById(500, function (Collection $media) use (
                $dryRun,
                $maxSeconds,
                $startedAt,
                &$continueAfter,
                &$failedIds
            ): bool {
                foreach ($media as $item) {
                    try {
                        $this->moveMedia($item, $dryRun);
                    } catch (Throwable $e) {
                        error('Media ' . $item->getKey() . ': ' . $e->getMessage());
                        $failedIds[] = $item->getKey();
                    }

                    if (! is_null($maxSeconds) && microtime(true) - $startedAt >= (int) $maxSeconds) {
                        $continueAfter = $item->getKey();

                        return false;
                    }
                }

                return true;
            });

        if (! is_null($continueAfter)) {
            ArtisanJob::dispatch(implode(' ', [
                'flux:move-media-to-private-disk',
                '--after=' . $continueAfter,
                '--max-seconds=' . $maxSeconds,
                ...array_map(fn (string $id): string => '--media=' . $id, $this->option('media')),
            ]));
        }

        info(($dryRun ? 'Media that would move: ' : 'Media moved: ') . $this->mediaCount);
        info(($dryRun ? 'Files that would move: ' : 'Files moved: ') . $this->fileCount);

        if ($this->missingCount) {
            warning('Media without an original file: ' . $this->missingCount);
        }

        if ($failedIds) {
            error('Media that could not be moved: ' . count($failedIds));
            report(new RuntimeException(
                count($failedIds) . ' media could not be moved, ids: '
                . implode(', ', array_slice($failedIds, 0, 100))
            ));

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

    protected function isSameDirectory(Filesystem $public, Filesystem $target): bool
    {
        return $public instanceof LocalFilesystemAdapter
            && $target instanceof LocalFilesystemAdapter
            && realpath($public->path('')) === realpath($target->path(''));
    }

    protected function logMove(Media $media, string $targetDisk, array $files): void
    {
        Log::build([
            'driver' => 'single',
            'path' => storage_path('logs/media-move.log'),
        ])
            ->info('Files are copied and checked, the media switches its disk now', [
                'media_id' => $media->getKey(),
                'from' => 'public',
                'to' => $targetDisk,
                'files' => $files,
            ]);
    }

    protected function moveMedia(Media $media, bool $dryRun): void
    {
        if ($this->targetDisk($media) === 'public') {
            return;
        }

        if ($dryRun) {
            $this->moveMediaFiles($media, true);

            return;
        }

        // Another run may have moved the media since it was loaded, only the current record counts
        Cache::lock('move-media-to-private-disk:' . $media->getKey(), 900)
            ->block(30, function () use ($media): void {
                if ($current = $media->fresh()) {
                    $this->moveMediaFiles($current, false);
                }
            });
    }

    protected function moveMediaFiles(Media $media, bool $dryRun): void
    {
        $targetDisk = $this->targetDisk($media);

        if ($targetDisk === 'public') {
            return;
        }

        $target = Storage::disk($targetDisk);
        $public = Storage::disk('public');
        $paths = PathGeneratorFactory::create($media);
        $original = $media->getPathRelativeToRoot();
        $hasOriginal = $public->exists($original);
        $conversions = array_merge(
            $public->files($paths->getPathForConversions($media)),
            $public->files($paths->getPathForResponsiveImages($media)),
        );
        $files = $hasOriginal ? array_merge([$original], $conversions) : $conversions;

        if ($this->isSameDirectory($public, $target)) {
            throw new RuntimeException('The public and the private disk are the same directory');
        }

        // The file was moved, but the record was set back to the public disk
        $isAlreadyMoved = ! $hasOriginal
            && $media->disk === 'public'
            && $target->exists($original)
            && $target->size($original) === (int) $media->size;

        if (! $hasOriginal && ! $isAlreadyMoved && $media->disk === 'public') {
            $this->missingCount++;
        }

        if (! $files && ! $isAlreadyMoved) {
            return;
        }

        if ($dryRun) {
            $this->mediaCount++;
            $this->fileCount += count($files);

            return;
        }

        $hasPublicOriginal = $hasOriginal && $media->disk === 'public';
        $hasPublicConversions = ($media->conversions_disk ?? $media->disk) === 'public';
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
            'disk' => $hasPublicOriginal || $isAlreadyMoved ? $targetDisk : null,
            'conversions_disk' => $hasPublicConversions ? $targetDisk : null,
        ]);

        $this->logMove($media, $targetDisk, $files);

        if ($attributes && ! $this->switchDisk($media, $attributes)) {
            if ($media->fresh()?->disk !== $targetDisk) {
                $target->delete($copied);
            }

            throw new RuntimeException('Changed while its files were copied');
        }

        if ($files && ! $public->delete($files)) {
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
