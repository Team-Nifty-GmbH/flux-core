<?php

namespace FluxErp\Http\Requests;

class ShareTargetUploadRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'action' => 'required|string',
            'files' => 'required|array|max:10',
            'files.*' => [
                'required',
                'file',
                'max:' . intdiv((int) config('media-library.max_file_size'), 1024),
            ],
        ];
    }
}
