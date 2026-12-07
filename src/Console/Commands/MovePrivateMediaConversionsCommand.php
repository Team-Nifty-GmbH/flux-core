<?php

namespace FluxErp\Console\Commands;

use FluxErp\Models\Media;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;
use Throwable;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;

class MovePrivateMediaConversionsCommand extends Command
{
    protected $description = 'Move the conversions of media whose original is not on the public disk to the disk of the original.';

    protected $signature = 'flux:move-private-media-conversions {--dry-run : Only count the media and files that would move}';

    public function handle(): int
    {
        $dryRun = $this->option('dry-run');
        $public = Storage::disk('public');
        $mediaCount = 0;
        $fileCount = 0;
        $failedCount = 0;

        resolve_static(Media::class, 'query')
            ->withoutGlobalScopes()
            ->where('conversions_disk', 'public')
            ->where('disk', '!=', 'public')
            ->chunkById(
                500,
                function (Collection $media) use ($dryRun, $public, &$mediaCount, &$fileCount, &$failedCount): void {
                    foreach ($media as $item) {
                        $files = $public->files(PathGeneratorFactory::create($item)->getPathForConversions($item));

                        if ($dryRun) {
                            $mediaCount++;
                            $fileCount += count($files);

                            continue;
                        }

                        foreach ($files as $file) {
                            if (! $this->copyFile($public, $item->disk, $file)) {
                                $failedCount++;

                                continue 2;
                            }
                        }

                        $item->conversions_disk = $item->disk;
                        $item->saveQuietly();
                        $mediaCount++;
                        $fileCount += count($files);

                        if (! $public->delete($files)) {
                            error('Public conversions of media ' . $item->getKey() . ' could not be deleted.');
                            $failedCount++;
                        }
                    }
                }
            );

        info(($dryRun ? 'Media that would move: ' : 'Media moved: ') . $mediaCount);
        info(($dryRun ? 'Files that would move: ' : 'Files moved: ') . $fileCount);

        if ($failedCount) {
            error('Media that could not be moved: ' . $failedCount);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    protected function copyFile(Filesystem $public, string $disk, string $file): bool
    {
        $stream = null;

        try {
            $stream = $public->readStream($file);

            return $stream && Storage::disk($disk)->writeStream($file, $stream);
        } catch (Throwable) {
            return false;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }
}
