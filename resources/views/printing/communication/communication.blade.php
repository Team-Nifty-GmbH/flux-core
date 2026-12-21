<x-flux::print.first-page-header>
    {!!
        implode(
            '<br>',
            array_map(
                fn (mixed $to): string => nl2br(e(is_array($to) ? data_get($to, 'full') ?? data_get($to, 'mail') : $to)),
                $model->to ?? []
            )
        )
    !!}
    <x-slot:right-block>
        <div style="display: inline-block">
            @section('first-page-right-block')
                <div style="font-size: 12px">
                    {{ ($model->date ?: now())->locale(app()->getLocale())->isoFormat('L') }}
                </div>
            @show
        </div>
    </x-slot:right-block>
</x-flux::print.first-page-header>
<main style="padding-top: 32px">
    <div>
        {!!
            filled($model->html_body)
                ? resolve_static(\FluxErp\Support\Html\RichTextSanitizer::class, 'sanitize', ['html' => $model->html_body])
                : nl2br(e($model->text_body ?? ''))
        !!}
    </div>
</main>
