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

    public function __construct(
        protected string $mediaTypeKey = 'media_type',
        protected bool $allowMediaId = false
    ) {}

    public static function isStagedPath(mixed $path): bool
    {
        $realPath = is_string($path) && $path !== '' && ! str_contains($path, "\0")
            ? realpath($path)
            : false;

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
        $mediaType = data_get($this->data, $this->mediaTypeKey);

        // MediaUploadType refuses a media type that is no string
        if (! is_null($mediaType) && ! is_string($mediaType)) {
            return;
        }

        $valid = match (strtolower($mediaType ?? '')) {
            '' => $value instanceof SplFileInfo
                || ($this->allowMediaId && is_array($value) && data_get($value, 'id'))
                || resolve_static(static::class, 'isStagedPath', ['path' => $value]),
            'base64' => is_string($value) && $this->base64FitsMaxFileSize($value),
            default => true,
        };

        if (! $valid) {
            $fail('The :attribute is not a valid file.')->translate();
        }
    }

    protected function base64FitsMaxFileSize(string $value): bool
    {
        $maxFileSize = config('media-library.max_file_size');

        // the length check spares decoding a payload that is too large anyway
        return strlen($value) <= (int) ceil($maxFileSize / 3) * 4 + 4096
            && strlen(base64_decode(Str::after($value, ','))) <= $maxFileSize;
    }
}
