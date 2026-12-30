{{-- COUR-3a.5: «Товарителница / ваучер» on the order page. Pure display of VoucherBlock's data: the state is the aggregate's, the texts are `shipments.*`, every button is
     re-authorised on the server (ViewOrder). $block: see App\Shipments\VoucherBlock::forOrder(); $manage: may this user edit orders; $page: the order page; $size: the chosen size or null. --}}
@php
    use App\Filament\Design\InfoHint;
    use App\Filament\Pages\Settings\CouriersSettings;
    use App\Shipments\VoucherMessages;

    $state = $block['state'];
    $shipment = $block['shipment'];
    $courier = $block['courier'];
    // COUR-4c: why a live waybill cannot be printed, looked up or cancelled now (WaybillRules), or null.
    $unavailable = $block['unavailable'];
    $usable = $manage && $unavailable === null;
    // VAL-4e: an amount is written by the ONE formatter (the currency's own decimals), never by hand from minor units: "25.50 EUR", "1500 JPY", "1.500 KWD".
    $prices = app(\App\Services\PriceDisplayFormatter::class);
    $money = static fn (?int $minor, ?string $currency): string => $currency === null ? '' : $prices->withCode(\EasyCo\Pricing\Money::fromMinorUnits((int) $minor, $currency));
    $caption = ['none' => 'none', 'requesting' => 'requesting', 'requesting_stale' => 'requesting', 'created' => 'created', 'failed' => 'failed', 'unknown' => 'unknown', 'cancel_requested' => 'cancel_requested', 'cancelled' => 'cancelled'][$state];
    $color = ['created' => 'success', 'failed' => 'danger', 'unknown' => 'warning', 'cancel_requested' => 'warning', 'requesting' => 'warning', 'cancelled' => 'gray', 'none' => 'gray'][$caption];
    $showStatusHint = in_array($state, ['none', 'created', 'failed', 'cancelled', 'unknown', 'cancel_requested'], true);
@endphp
<div class="vb" data-voucher-block data-voucher-state="{{ $state }}">
    <div class="vb-head">
        <x-filament::badge :color="$color" size="sm" data-voucher-caption>{{ __('shipments.state.'.$caption) }}</x-filament::badge>
        @if ($shipment !== null && $block['attempt'] > 1)
            <span class="vb-muted">{{ __('shipments.block.attempt', ['n' => $block['attempt']]) }}</span>
        @endif
        @if ($showStatusHint)
            {!! InfoHint::make((string) __('shipments.block.status_hint'), 'voucher_status') !!}
        @endif
    </div>

    {{-- 3: requesting --}}
    @if ($state === 'requesting')
        <p class="vb-line" data-voucher-note="requesting">{{ __('shipments.block.requesting') }}</p>
    @endif

    @if ($state === 'requesting_stale')
        <p class="vb-line" data-voucher-note="requesting_stale">{{ __('shipments.block.requesting_stale') }}</p>
    @endif

    {{-- 4: created --}}
    @if ($shipment !== null && ($state === 'created' || ($unavailable !== null && filled($shipment['tracking']))))
        <dl class="vb-facts">
            <dt>{{ __('shipments.block.tracking') }}</dt>
            <dd>
                <span class="vb-copy" x-data="{ done: false }">
                    <code data-voucher-tracking>{{ $shipment['tracking'] }}</code>
                    <button type="button" class="vb-copy-btn" title="{{ __('shipments.block.copy') }}" x-on:click="navigator.clipboard?.writeText(@js((string) $shipment['tracking'])); done = true; setTimeout(() => done = false, 1500)">
                        <span x-show="! done">{{ __('shipments.block.copy') }}</span><span x-show="done" x-cloak>{{ __('shipments.block.copied') }}</span>
                    </button>
                </span>
            </dd>
            @if (count($shipment['parcels']) > 0)
                <dt>{{ __('shipments.block.parcel') }}</dt>
                <dd data-voucher-parcels>{{ implode(', ', $shipment['parcels']) }}</dd>
            @endif
            @if ($shipment['size'] !== null)
                <dt>{{ __('shipments.block.size') }}</dt>
                <dd data-voucher-size>{{ __('shipments.sizes.'.$courier.'.'.$shipment['size']) }}</dd>
            @endif
            <dt>{{ __('shipments.block.collect') }}</dt>
            <dd data-voucher-cod>{{ $shipment['codMinor'] !== null ? $money($shipment['codMinor'], $shipment['currency']) : __('shipments.block.collect_none') }}</dd>
            @if ($block['recipient'] !== null)
                <dt>{{ __('shipments.block.phone') }}</dt>
                <dd data-voucher-phone>{{ $block['recipient']['phone'] }}</dd>
            @endif
        </dl>
        @if ($usable && $state === 'created')
            <div class="vb-actions">
                {{-- COUR-3a.7: a real link, so the label opens in a new tab straight from the click (no popup blocker) and is printed from the browser's viewer --}}
                <x-filament::button size="sm" color="gray" tag="a" :href="route('filament.admin.orders.voucher-label', ['order' => $page->record->getKey()])" target="_blank" rel="noopener noreferrer" data-voucher-label>
                    {{ __('shipments.block.label') }}
                </x-filament::button>
                {{ $page->cancelVoucherAction }}
            </div>
        @endif
    @endif

    {{-- 5: failed --}}
    @if ($state === 'failed' && $shipment !== null)
        <div class="vb-warn" data-voucher-note="failed">
            <strong>{{ __('shipments.block.failed_title') }}</strong>
            <span data-voucher-reason>{{ VoucherMessages::reason($shipment['errorCode'], $courier) }}</span>
            <span class="vb-muted">{{ VoucherMessages::text('shipments.block.failed_todo', $courier) }}</span>
        </div>
    @endif

    {{-- 6: unknown --}}
    @if ($state === 'unknown')
        <div class="vb-warn" data-voucher-note="unknown">
            <strong>{{ VoucherMessages::text('shipments.block.unknown_title', $courier) }}</strong>
            <span>{{ VoucherMessages::text('shipments.block.unknown_text', $courier) }}</span>
        </div>
    @endif

    {{-- 7: cancel_requested --}}
    @if ($state === 'cancel_requested')
        <div class="vb-warn" data-voucher-note="cancel_requested">
            <strong>{{ __('shipments.block.cancel_requested_title') }}</strong>
            <span>{{ VoucherMessages::text('shipments.block.cancel_requested_text', $courier) }}</span>
        </div>
    @endif

    @if ($usable && in_array($state, ['unknown', 'requesting_stale'], true))
        <div class="vb-actions">{{ $page->resolveVoucherAction }}</div>
    @endif
    @if ($usable && $state === 'cancel_requested')
        <div class="vb-actions">{{ $page->cancelVoucherAction }}</div>
    @endif

    {{-- COUR-4c: the courier is off or nothing can talk to it: the number and the state stay, the buttons do not --}}
    @if ($unavailable !== null)
        <p class="vb-warn" data-voucher-unavailable="{{ $unavailable }}">{{ VoucherMessages::text('shipments.block.unavailable.'.$unavailable, $courier) }}</p>
    @endif

    {{-- COUR-4c.1: the manual number action is hidden while this waybill has a number --}}
    @if ($manage && $block['manualLocked'])
        <p class="vb-muted" data-voucher-manual-locked>{{ __('shipments.block.manual_locked') }}</p>
    @endif

    {{-- 2, 5, 8: no form, and why --}}
    @if (! $block['showForm'] && $block['why'] !== null)
        <p class="vb-line" data-voucher-why="{{ $block['why'] }}">
            @if ($block['why'] === 'sender_missing')
                {{ VoucherMessages::text('shipments.block.sender_missing', $courier) }}
                <a class="vb-link" href="{{ CouriersSettings::getUrl(['courier' => $courier]) }}">{{ __('shipments.block.sender_link') }}</a>
            @else
                {{ __('shipments.block.why.'.$block['why']) }}
            @endif
        </p>
    @endif

    {{-- 1, 5, 8: the create form --}}
    @if ($block['showForm'] && $manage)
        <div class="vb-form" data-voucher-form x-data="{ size: $wire.entangle('voucherSize') }">
            @if ($block['recipient'] !== null)
                <dl class="vb-facts">
                    <dt>{{ __('shipments.block.recipient') }}</dt>
                    <dd data-voucher-recipient>{{ $block['recipient']['name'] }}</dd>
                    <dt>{{ __('shipments.block.phone') }}</dt>
                    <dd data-voucher-phone>{{ $block['recipient']['phone'] }}</dd>
                </dl>
                @if (! $block['recipient']['phoneValid'])
                    <p class="vb-warn" data-voucher-phone-warning>{{ VoucherMessages::reason('phone_invalid', $courier) }}</p>
                @endif
                {{-- module_api 1.3: the SMS line is BOX NOW's own: another courier's block does not say it --}}
                <p class="vb-muted">
                    @if ($courier === \App\Couriers\CourierDirectory::BOXNOW)
                        {{ __('shipments.block.sms') }}
                    @endif
                    {!! InfoHint::make((string) __('shipments.block.phone_hint'), 'voucher_phone') !!}
                </p>
            @endif

            @if ($block['collect'] !== null)
                @if ($block['collect']['kind'] === 'cod')
                    <p class="vb-line" data-voucher-collect="cod">{{ __('shipments.block.collect_cod', ['amount' => $money($block['collect']['minor'], $block['collect']['currency'])]) }}</p>
                @elseif ($block['collect']['kind'] === 'unpaid')
                    <p class="vb-warn" data-voucher-collect="unpaid">{{ __('shipments.block.collect_unpaid') }}</p>
                @elseif ($block['collect']['kind'] === 'prepaid')
                    <p class="vb-line" data-voucher-collect="prepaid">{{ __('shipments.block.collect_prepaid') }}</p>
                @else
                    <p class="vb-warn" data-voucher-collect="unclear">{{ VoucherMessages::reason('cod_state_unclear', $courier) }}</p>
                @endif
            @endif

            {{-- X3 (MOD-4): a courier's own panel replaces the size buttons; the form's values are `voucherInput.*` on the page. No panel (BOX NOW) = the size buttons, as always. --}}
            {{-- $panelHtml was drawn by ViewOrder::render() BEFORE this page started to render (MOD-5 / A4); null = no panel or it failed (logged). --}}
            @php $panelHtml = $panelHtml ?? null; @endphp
            @if ($panelHtml !== null)
                <div class="vb-panel ec-panel" data-voucher-panel="{{ $courier }}">{!! $panelHtml !!}</div>
            @else
                <fieldset class="vb-sizes" role="radiogroup" aria-label="{{ __('shipments.block.size_label') }}">
                    <legend>{{ __('shipments.block.size_label') }}</legend>
                    @foreach ($block['sizes'] as $code)
                        <label class="vb-size" data-voucher-size-option="{{ $code }}">
                            <input type="radio" name="voucher_size" value="{{ $code }}" x-model="size" @checked($size === (string) $code)>
                            <span>{{ __('shipments.sizes.'.$courier.'.'.$code) }}</span>
                        </label>
                    @endforeach
                </fieldset>
            @endif

            <div class="vb-actions">
                @if ($panelHtml !== null)
                    <x-filament::button size="sm" wire:click="createVoucher" wire:loading.attr="disabled" wire:target="createVoucher" data-voucher-create>
                        {{ __('shipments.block.create') }}
                    </x-filament::button>
                @else
                <x-filament::button size="sm" wire:click="createVoucher" wire:loading.attr="disabled" wire:target="createVoucher" :disabled="blank($size)" x-bind:disabled="! size" x-bind:aria-disabled="! size" x-bind:class="{ 'fi-disabled': ! size }" data-voucher-create>
                    {{ __('shipments.block.create') }}
                </x-filament::button>
                @endif
            </div>
        </div>
    @endif

    {{-- history --}}
    @if (count($block['history']) > 0)
        <details class="vb-history" data-voucher-history @if (count($block['history']) <= 3) open @endif>
            <summary>{{ __('shipments.block.history', ['n' => count($block['history'])]) }}</summary>
            <ul>
                @foreach ($block['history'] as $row)
                    <li>
                        <span class="vb-muted">{{ $row['when'] }}</span>
                        {{ VoucherMessages::text('shipments.event.'.$row['event'], $courier) }}
                        <span class="vb-muted">· {{ __('shipments.source.'.$row['source']) }}@if ($row['attempt'] > 1) · {{ __('shipments.block.attempt', ['n' => $row['attempt']]) }}@endif</span>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</div>
