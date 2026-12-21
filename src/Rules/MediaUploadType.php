<?php

namespace FluxErp\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use SplFileInfo;

class MediaUploadType implements DataAwareRule, ValidationRule
{
    protected array $data;

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_null($value) && ! is_string($value)
            || ! in_array(strtolower($value ?? ''), ['', 'base64', 'url', 'string', 'stream'], true)
        ) {
            $fail(':input is not a valid :attribute.')->translate();

            return;
        }

        $method = 'addMediaFrom' . ucfirst(strtolower($value ?? ''));

        $model = $this->data['model_type'] ?? null;

        if (! $model) {
            $fail('model_type is not defined.')->translate();

            return;
        }

        $modelClass = morphed_model($model);
        if ($modelClass
            && $value
            && ! method_exists(app($modelClass), $method)
        ) {
            $fail(':input is not a valid :attribute.')->translate();

            return;
        }

        $valid = match (strtolower($value ?? '')) {
            'base64' => is_string($this->data['media'] ?? null) && base64_decode($this->data['media']),
            'url' => Str::isUrl($this->data['media']),
            'string' => is_string($this->data['media']),
            'stream' => is_resource($this->data['media']),
            default => ($this->data['media'] ?? null) instanceof SplFileInfo
                || resolve_static(MediaSource::class, 'isStagedPath', ['path' => $this->data['media'] ?? null]),
        };

        if (! $valid) {
            $fail(sprintf('Media is not a valid %s.', $value))->translate();
        }
    }
}
