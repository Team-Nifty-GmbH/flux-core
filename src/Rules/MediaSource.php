<?php

namespace FluxErp\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use SplFileInfo;
use Throwable;

/**
 * Checks the file a media action reads. A file given as a path has to sit in a
 * staging directory (temp dir or the Livewire upload folder). File objects only
 * come from server code or a real upload and are accepted as they are.
 */
class MediaSource implements DataAwareRule, ValidationRule
{
    protected array $data = [];

    public static function isStagedPath(mixed $path): bool
    {
        $realPath = is_string($path) && $path !== '' && ! str_contains($path, "\0") ? realpath($path) : false;

        if ($realPath === false || ! is_file($realPath)) {
            return false;
        }

        foreach (static::stagingDirectories() as $directory) {
            if (str_starts_with($realPath, $directory . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    protected static function stagingDirectories(): array
    {
        $directories = [sys_get_temp_dir()];

        try {
            $directories[] = FileUploadConfiguration::storage()->path(FileUploadConfiguration::path());
        } catch (Throwable) {
            // ponytail: an upload disk without local paths has no folder to allow
        }

        return array_filter(array_map(
            fn (string $directory): string|false => realpath($directory),
            $directories
        ));
    }

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $mediaType = strtolower(
            (string) data_get(
                $this->data,
                Str::contains($attribute, '.') ? Str::beforeLast($attribute, '.') . '.media_type' : 'media_type'
            )
        );

        $valid = match ($mediaType) {
            '' => $value instanceof SplFileInfo || is_array($value) || static::isStagedPath($value),
            'base64' => is_string($value)
                && strlen($value) <= (int) ceil(config('media-library.max_file_size') / 3) * 4,
            default => true,
        };

        if (! $valid) {
            $fail('The :attribute is not a valid file.')->translate();
        }
    }
}
