{{-- The body of an order the customer may read: items, totals, delivery, note, payment (+ bank / cash-on-delivery). Shared by the order-received page and the account's order detail (ACC-3b-1). $order has OrderReceivedReader::find()'s shape (lines, shipping, subtotal, discount, total, destination, note, payment). --}}
        <h2 class="sf-section-title">{{ __('storefront.received_items') }}</h2>
        <ul class="sf-received-lines">
            @foreach ($order['lines'] as $line)
                <li class="sf-received-line">
                    <span class="sf-received-line-name">{{ $line['name'] }}@if ($line['label'] !== '') <span class="sf-received-line-label">({{ $line['label'] }})</span>@endif</span>
                    <span class="sf-received-line-qty">{{ __('storefront.received_quantity') }}: {{ $line['quantity'] }}</span>
                    <span class="sf-received-line-total">{{ $line['total'] }}</span>
                </li>
            @endforeach
        </ul>

        <dl class="sf-cart-totals">
            <div class="sf-cart-total-row">
                <dt class="sf-cart-total-caption">{{ __('storefront.received_subtotal') }}</dt>
                <dd class="sf-cart-total-amount">{{ $order['subtotal'] }}</dd>
            </div>
            @if ($order['discount'] !== null)
                <div class="sf-cart-total-row sf-cart-total-discount">
                    <dt class="sf-cart-total-caption">{{ $order['discount']['code'] !== null ? __('storefront.received_discount_code', ['code' => $order['discount']['code']]) : __('storefront.received_discount') }}</dt>
                    <dd class="sf-cart-total-amount">-{{ $order['discount']['amount'] }}</dd>
                </div>
            @endif
            @if ($order['shipping'] !== null)
                <div class="sf-cart-total-row">
                    <dt class="sf-cart-total-caption">{{ __('storefront.received_shipping') }}: {{ $order['shipping']['name'] }}@if ($order['shipping']['courier'] !== null) / {{ $order['shipping']['courier'] }}@endif</dt>
                    <dd class="sf-cart-total-amount">{{ $order['shipping']['free'] ? __('storefront.received_free') : $order['shipping']['price'] }}</dd>
                </div>
            @endif
            <div class="sf-cart-total-row sf-cart-total-grand">
                <dt class="sf-cart-total-caption">{{ __('storefront.received_total') }}</dt>
                <dd class="sf-cart-total-amount">{{ $order['total'] }}</dd>
            </div>
        </dl>

        <h2 class="sf-section-title">{{ $order['destination']['kind'] === 'pickup_point' ? __('storefront.received_pickup_point') : __('storefront.received_destination') }}</h2>
        <address class="sf-received-destination">
            @if ($order['destination']['pickup_kind'] !== null)
                <span class="sf-received-destination-line sf-received-destination-kind">{{ $order['destination']['pickup_kind'] === 'locker' ? __('storefront.received_kind_locker') : __('storefront.received_kind_office') }}</span>
            @endif
            @foreach ($order['destination']['lines'] as $part)
                <span class="sf-received-destination-line">{{ $part }}</span>
            @endforeach
        </address>
        @if (($order['delivery_notice_email'] ?? null) !== null)
            {{-- ACC-3c: the second address that also receives the delivery mails (escaped text; this body is only ever shown on a private, no-store page). --}}
            <p class="sf-received-delivery-notice">{{ __('storefront.received_delivery_notice') }}: {{ $order['delivery_notice_email'] }}</p>
        @endif
        @if ($order['note'] !== null)
            {{-- The customer's note: escaped text, its line breaks kept by CSS (white-space: pre-line), never <br> or markup. --}}
            <p class="sf-received-note">{{ __('storefront.received_note') }}: {{ $order['note'] }}</p>
        @endif

        <h2 class="sf-section-title">{{ __('storefront.received_payment') }}</h2>
        @php($methodKey = 'storefront.payment_methods.'.$order['payment']['method'])
        <p class="sf-received-payment">{{ __($methodKey) === $methodKey ? $order['payment']['method'] : __($methodKey) }}</p>

        @if ($order['payment']['bank'] !== null)
            @include('storefront.partials.bank-transfer-block', ['bank' => $order['payment']['bank']])
        @endif

        @if ($order['payment']['cash_on_delivery_due'] !== null)
            <p class="sf-cod-note">{{ __('mail.payment.cash_on_delivery_due', ['amount' => $order['payment']['cash_on_delivery_due']]) }}</p>
        @endif
