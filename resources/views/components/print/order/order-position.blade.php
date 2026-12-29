@use(Illuminate\Support\Facades\Blade; use Illuminate\Support\Number)
@php
    $descriptionChunks = split_html_for_print(
        render_editor_blade($position->description, ['position' => $position])->toHtml()
    );
    $rowBackground = ($loop ?? false) && $loop->odd ? 'background: #f2f4f7;' : '';
    $rowBottomPadding = $descriptionChunks === [] ? 'padding-bottom: 8px;' : '';
    $showPrice = $position->total_net_price
        && ! (
            $position->product_configuration_group_item_id
            && bccomp($position->total_net_price, 0) === 0
        );
@endphp
<tbody>
    <tr
        @if ($rowBackground)
            style="{{ $rowBackground }}"
        @endif
    >
        <td
            class="pos"
            style="
                padding-top: 8px;
                padding-right: 32px;
                vertical-align: top;
                {{ $rowBottomPadding }}
            "
        >
            {{ $position->total_net_price ? $position->slug_position : '' }}
        </td>
        <td
            style="padding-top: 8px; padding-right: 32px; vertical-align: top; {{ $rowBottomPadding }} padding-left: {{ $position->depth * 15 }}px;"
        >
            @if ($position->is_alternative)
                <x-badge
                    color="amber"
                    style="margin-bottom: 8px"
                    :text="__('Alternative')"
                    position="right"
                />
            @endif

            <p
                style="
                    font-style: italic;
                    font-size: 12px;
                    margin: 0;
                    padding: 0;
                "
            >{{ $position->product_number }}</p>
            <p style="font-weight: 600; margin: 0; padding: 0">
                {{ render_editor_blade($position->name, ['position' => $position]) }}
            </p>
            @if ($position->system_delivery_date)
                <p style="font-size: 12px; margin: 0; padding: 0">
                    {{ __('Performance Date') }}: {{ $position->system_delivery_date->locale(app()->getLocale())->isoFormat('L') }}
                    @if ($position->system_delivery_date_end && $position->system_delivery_date_end->format('Y-m-d') !== $position->system_delivery_date->format('Y-m-d'))
                        {{ __('to') }}
                        {{ $position->system_delivery_date_end->locale(app()->getLocale())->isoFormat('L') }}
                    @endif
                </p>
            @endif
        </td>
        <td
            style="
                padding-top: 8px;
                padding-right: 32px;
                text-align: center;
                vertical-align: top;
                {{ $rowBottomPadding }}
            "
        >
            @if (! $position->is_free_text && ! $position->is_bundle_position)
                {{ Number::format($position->amount) }}
                {{ data_get($position, 'product.unit.abbreviation') }}
            @endif
        </td>
        <td
            style="
                padding-top: 8px;
                text-align: right;
                vertical-align: top;
                {{ $rowBottomPadding }}
            "
        >
            @php
                $totalBasePrice = $isNet ? $position->total_base_net_price : $position->total_base_gross_price;
                $totalPrice = $isNet ? $position->total_net_price : $position->total_gross_price;
            @endphp

            @if (! is_null($totalBasePrice) && bccomp($totalBasePrice, $totalPrice ?? 0, 2) === 1)
                <div style="font-size: 12px; white-space: nowrap">
                    <div style="text-decoration: line-through">
                        {{ Number::currency($totalBasePrice) }}
                    </div>
                    <div>
                        -{{ Number::percentage(bcmul(diff_percentage($totalBasePrice, $totalPrice), 100), maxPrecision: 2) }}
                    </div>
                </div>
            @endif

            {{ $showPrice ? Number::currency($totalPrice) : null }}
        </td>
    </tr>
    @foreach ($descriptionChunks as $chunk)
        <tr
            @if ($rowBackground)
                style="{{ $rowBackground }}"
            @endif
        >
            <td class="pos"></td>
            <td
                style="font-size: 12px; line-height: 16px; vertical-align: top; padding-right: 32px; {{ $loop->last ? 'padding-bottom: 8px;' : '' }} padding-left: {{ $position->depth * 15 }}px;"
            >
                {!! $chunk !!}
            </td>
            <td></td>
            <td></td>
        </tr>
    @endforeach
</tbody>
