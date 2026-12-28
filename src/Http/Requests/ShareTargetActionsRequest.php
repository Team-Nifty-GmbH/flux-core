<?php

namespace FluxErp\Http\Requests;

class ShareTargetActionsRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'mime_types' => 'required|array|max:10',
            'mime_types.*' => 'required|string|max:255',
        ];
    }
}
