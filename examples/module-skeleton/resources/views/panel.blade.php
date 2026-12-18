{{-- The skeleton's panel. Plain markup and the ec-* classes of the kit only (module-api.md §9): no style, no Alpine, no button (the create action is the core's). --}}
{{-- Gets $block (an allow-list of the order's facts, §8.5) and $courier. Its fields bind to voucherInput.*; the module's assembler must validate every value it gets. --}}
@php($weight = $block['parcelWeightGrams'] ?? null)
<div class="ec-panel-grid">
    <div class="ec-row">
        <div>
            <label class="ec-label" for="ec-skeleton-weight">{{ __('skeleton::messages.panel.weight') }}</label>
            <span class="ec-tip" tabindex="0" aria-describedby="ec-skeleton-weight-tip"><span class="ec-tip__text" role="tooltip" id="ec-skeleton-weight-tip">{{ __('skeleton::messages.panel.weight_tip') }}</span></span>
        </div>
        <input class="ec-field ec-field--short" type="number" id="ec-skeleton-weight" min="1" step="1" wire:model.blur="voucherInput.weight" aria-describedby="ec-skeleton-weight-tip" @if ($weight !== null) placeholder="{{ $weight }}" @endif>
        <span class="ec-hint">{{ __('skeleton::messages.panel.weight_unit') }}</span>
    </div>
    <fieldset class="ec-choice-group">
        <legend class="ec-label">{{ __('skeleton::messages.panel.pack') }}</legend>
        <label class="ec-choice">
            <input type="radio" name="skeleton-pack" value="box" wire:model.live="voucherInput.pack">
            <span>{{ __('skeleton::messages.panel.pack_box') }}</span>
        </label>
        <label class="ec-choice">
            <input type="radio" name="skeleton-pack" value="envelope" wire:model.live="voucherInput.pack">
            <span>{{ __('skeleton::messages.panel.pack_envelope') }}</span>
        </label>
    </fieldset>
    @if ($weight === null)
        <p class="ec-info">{{ __('skeleton::messages.panel.no_weight') }}</p>
    @endif
</div>
