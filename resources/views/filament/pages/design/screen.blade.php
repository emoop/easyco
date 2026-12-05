{{-- «Дизайн» (DS-2a): the zone list, the palette, the schema of the layout, the preview frame and the properties. Everything is a real <button type="button">; the state lives in the Livewire page
     (app/Filament/Pages/Design/DesignScreen.php). The admin sidebar starts collapsed on this page and opens again with the header button «Към админа» (and when the page is left). --}}
<x-filament-panels::page>
    @vite('resources/css/design-screen.css')

    <div class="ds" x-data="{ was: null }" x-init="was = $store.sidebar.isOpen; $store.sidebar.close()" x-on:beforeunload.window="was && $store.sidebar.open()">
        <nav class="ds-zones" aria-label="{{ __('design.zones_title') }}">
            <h2 class="ds-h">{{ __('design.zones_title') }}</h2>
            <ul>
                {{-- DRIBNI-5: the order of the groups; a divider (a closed class, the menu's own grey line) between the groups --}}
                @foreach (['topbar', 'header', 'footer', 'checkout', '|', 'home', 'page', 'badges', 'content', 'notfound', 'catalog', 'sidebar', '|', 'product', 'sections', 'summary', 'below'] as $zone)
                    @if ($zone === '|')
                        <li class="ds-zone-divider" role="presentation" aria-hidden="true"></li>
                        @continue
                    @endif
                    <li>
                        @if (array_key_exists($zone, \App\Filament\Pages\Design\DesignScreen::ZONES))
                            <button type="button" class="ds-zone @if ($this->zone === $zone) ds-zone-on @endif" @if ($this->zone === $zone) aria-current="true" @endif wire:click="selectZone('{{ $zone }}')">{{ __('design.zones.'.$zone) }}</button>
                        @else
                            <button type="button" class="ds-zone" disabled title="{{ __('design.soon') }}">{{ __('design.zones.'.$zone) }} <small>{{ __('design.soon') }}</small></button>
                        @endif
                    </li>
                @endforeach
            </ul>
        </nav>

        <div class="ds-main">
            @php($zoneObject = $this->zoneObject())
            <div class="ds-bar">
                @if ($zoneObject->hasDevices())
                    <div class="ds-devices" role="group" aria-label="{{ __('design.device_label') }}">
                        @foreach ($zoneObject->layouts() as $device)
                            <button type="button" class="ds-btn @if ($this->device === $device) ds-btn-on @endif" aria-pressed="{{ $this->device === $device ? 'true' : 'false' }}" wire:click="setDevice('{{ $device }}')">{{ __('design.devices.'.$device) }}</button>
                        @endforeach
                    </div>
                @endif
                @if ($this->dirty)
                    <span class="ds-tag ds-tag-warn">{{ __('design.preview.unsaved') }}</span>
                @endif
            </div>

            {{-- DES-CONT: a zone with «+ Добави компонент» has no component bar --}}
            @unless ($this->isForm() || $zoneObject instanceof \App\Filament\Design\Zones\HasComponentPicker)
                @include('filament.pages.design.partials.palette')
            @endunless
            @include($zoneObject->schemaView())
            @include('filament.pages.design.partials.preview')
        </div>

        {{-- DES-PICK: on a narrow screen the settings are below the preview: a newly added component scrolls them into view --}}
        <aside class="ds-props" aria-labelledby="ds-props-title" x-on:ds-component-added.window="window.innerWidth < 1100 && setTimeout(() => $el.scrollIntoView({ block: 'start' }), 350)">
            <h2 class="ds-h" id="ds-props-title">{{ __('design.props.title') }}</h2>
            {{-- DS-5: the panel has ONE button, «Приложи» (it stores the working copy, it never publishes). Touching any field marks the panel as holding un-applied edits (client side, no request). --}}
            <form novalidate wire:submit="apply" x-on:input="$wire.panelDirty = true" x-on:change="$wire.panelDirty = true" x-on:click="if ($event.target.closest('[role=switch], [role=option]')) $wire.panelDirty = true">
                {{ $this->getSchema('propsForm') }}
                <button type="submit" class="ds-btn ds-btn-primary">{{ __('design.actions.apply') }}</button>
            </form>
        </aside>
    </div>
</x-filament-panels::page>
