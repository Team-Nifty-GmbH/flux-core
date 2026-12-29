<table style="font-size: 10px; width: 100%; page-break-inside: avoid">
    <tr style="font-size: {{ $senderFontSize ?? 6 }}pt; line-height: 0.84em">
        <td colspan="2">
            @section('tenant_address')
                {{ $tenant->postal_address_one_line }}
            @show
        </td>
    </tr>
    <tr>
        <td>
            @section('address')
                <div
                    style="
                        width: {{ $addressWidth ?? 200 }}pt;
                        font-size: {{ $addressFontSize ?? 7.5 }}pt;
                        line-height: 0.84em;
                        word-wrap: break-word;
                    "
                >
                    {!! implode('<br />', array_map('e', $model->postal_address)) !!}
                </div>
            @show
        </td>
        <td style="text-align: right; vertical-align: top">
            @section('logo')
                <div
                    style="
                        float: right;
                        display: inline-block;
                        max-height: 288px;
                        text-align: right;
                    "
                >
                    @if ($tenant?->logo_small)
                        <img
                            style="max-width: 100px; max-height: 50px"
                            src="{{ $tenant->logo_small }}"
                            alt="logo-small"
                        />
                    @endif
                </div>
            @show
        </td>
    </tr>
</table>
