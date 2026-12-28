<?php

namespace FluxErp\Http\Requests;

class ShareTargetTokenRequest extends BaseFormRequest
{
    public function rules(): array
    {
        return [
            'device_id' => 'required|string|max:200',
        ];
    }
}
