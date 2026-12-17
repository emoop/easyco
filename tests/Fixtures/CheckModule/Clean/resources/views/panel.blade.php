{{-- a clean panel: the kit's classes, wire:model on voucherInput.*, Blade directives inside a tag, a partial --}}
<div class="ec-panel-grid">
    <div class="ec-row">
        <label class="ec-label" for="ec-weight">Weight</label>
        <input class="ec-field ec-field--short" type="number" id="ec-weight" wire:model.blur="voucherInput.weight" @if ($weight !== null) placeholder="{{ $weight }}" @else required @endif>
        <span class="ec-hint">g</span>
    </div>
    @include('check-clean::note')
    <a class="ec-button ec-button--primary" href="/admin/couriers">Settings</a>
</div>
