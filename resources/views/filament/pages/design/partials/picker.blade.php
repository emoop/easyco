{{-- DES-PICK: the inside of «+ Добави компонент»: search (browser only, no request), groups, tiles. Real buttons: Tab reaches each, Enter chooses; Esc closes the slide-over (Filament). --}}
@php($text = static fn (array $tiles): string => implode("\n", array_map(static fn (array $tile): string => $tile['label'].' '.$tile['description'], $tiles)))
<div class="ds-pick" x-data="{
    q: '',
    plain(text) { return text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLocaleLowerCase('bg') },
    has(text) { return this.plain(text).includes(this.plain(this.q.trim())) },
}">
    <input type="search" class="ds-pick-search" autofocus x-model="q" x-on:keydown.enter.prevent placeholder="{{ __('design.picker.search') }}" aria-label="{{ __('design.picker.search') }}">

    @foreach ($groups as $group => $tiles)
        <section data-ds-group="{{ $group }}" data-search="{{ $text($tiles) }}" x-show="has($el.dataset.search)">
            <h3>{{ __('design.picker.groups.'.$group) }}</h3>
            <div class="ds-pick-tiles">
                @foreach ($tiles as $tile)
                    <button type="button" class="ds-pick-tile" data-ds-pick="{{ $tile['type'] }}" data-search="{{ $text([$tile]) }}" x-show="has($el.dataset.search)"
                        wire:click="callMountedAction({ type: @js($tile['type']) })" @disabled($tile['reason'] !== null)>
                        <x-filament::icon :icon="$tile['icon']" class="ds-pick-icon" />
                        <span>
                            <strong>{{ $tile['label'] }}</strong>
                            @if ($tile['description'] !== '')<small>{{ $tile['description'] }}</small>@endif
                            @if (($tile['hint'] ?? null) !== null)<small class="ds-pick-hint">{{ $tile['hint'] }}</small>@endif
                            @if ($tile['reason'] !== null)<small class="ds-pick-reason">{{ $tile['reason'] }}</small>@endif
                        </span>
                    </button>
                @endforeach
            </div>
        </section>
    @endforeach

    <p class="ds-note" role="status" data-search="{{ $text(array_merge([], ...array_values($groups))) }}" x-show="! has($el.dataset.search)" style="display: none">{{ __('design.picker.empty') }}</p>
</div>
