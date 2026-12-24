{{-- Gives its content bankCodeLabel(countryId): the label of the national bank code for the selected bank country. --}}
<div
    {{ $attributes }}
    x-data="{
        bankCountryIsos: @js(resolve_static(\FluxErp\Models\Country::class, 'query')->whereIn('iso_alpha2', ['US', 'AU'])->pluck('iso_alpha2', 'id')),
        bankCodeLabel(countryId) {
            return (
                { US: @js(__('Routing number')), AU: @js(__('BSB')) }[
                    this.bankCountryIsos[countryId]
                ] ?? @js(__('Bank code'))
            );
        },
    }"
>
    {{ $slot }}
</div>
