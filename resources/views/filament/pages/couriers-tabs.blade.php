{{-- COUR-UI-1: the row of courier tabs. A tab is a button (no link, no page load): it sets the page's `courier` property, which loads that courier's STORED values.
     Leaving with unsaved changes asks first: `dirty()` compares the form's client state ($wire.data, a blank secret is null on both sides) with the picture taken after
     every load and save (the page dispatches `courier-baseline`). $tabs: code, name, state (off|ready|missing); $intro: the page's explanation as an info icon. --}}
@props([])
<div class="cr-tabs"
     x-data="{
        base: null,
        snap() { return JSON.stringify($wire.data ?? {}, (key, value) => (value === '' ? null : value)); },
        // while the picture is being retaken (Filament settles the new fields first) nothing counts as a change
        take() { this.base = null; setTimeout(() => { this.base = this.snap(); }, 80); },
        dirty() { return this.base !== null && this.snap() !== this.base; },
        go(code) {
            // the LIVE value: x-data is evaluated once and kept across Livewire's morphs, so nothing that changes between renders may be baked into it
            if ($wire.courier === code) { return; }
            if (this.dirty() && ! window.confirm(@js($leaveText))) { return; }
            $wire.set('courier', code);
        },
     }"
     x-init="take()"
     x-on:courier-baseline.window="take()">
    <div class="cr-tabs-row" role="tablist" aria-label="{{ __('couriers.tabs.aria_label') }}">
        @foreach ($tabs as $tab)
            <button type="button" role="tab" class="cr-tab" data-courier-tab="{{ $tab['code'] }}" data-state="{{ $tab['state'] }}"
                    aria-selected="{{ $tab['code'] === $selected ? 'true' : 'false' }}" x-on:click="go(@js($tab['code']))">
                <span class="cr-dot cr-dot-{{ $tab['state'] }}" aria-hidden="true"></span>
                <span class="cr-tab-name">{{ $tab['name'] }}</span>
                <span class="cr-tab-state">{{ __('couriers.state.'.$tab['state']) }}</span>
            </button>
        @endforeach
        <span class="cr-tabs-info">{!! $intro !!}</span>
    </div>
</div>
