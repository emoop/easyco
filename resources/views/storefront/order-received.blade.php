@extends('storefront.layout')

@section('content')
    <section class="sf-received">
        @if ($full)
            <h1 class="sf-title">{{ __('storefront.received_heading') }}</h1>
            <p class="sf-received-greeting">{{ __('storefront.received_greeting', ['name' => $order['first_name']]) }}</p>
            <p class="sf-received-email">{{ __('storefront.received_email_sent', ['email' => $order['email']]) }}</p>

            <dl class="sf-received-facts">
                <div class="sf-received-fact">
                    <dt>{{ __('storefront.received_number') }}</dt>
                    <dd>{{ $order['number'] }}</dd>
                </div>
                <div class="sf-received-fact">
                    <dt>{{ __('storefront.received_date') }}</dt>
                    <dd>{{ $order['placed_at'] }}</dd>
                </div>
            </dl>

            @include('storefront.partials.order-body')
        @else
            {{-- SEC-4b: past the first hour the link shows the number only: no personal data, no lines, no totals. --}}
            <h1 class="sf-title">{{ __('storefront.received_limited_heading', ['number' => $order['number']]) }}</h1>
            {{-- SEC-4b.1: a bank transfer still owed keeps its payment block, so the buyer can pay; nothing else of the order. --}}
            @if ($bank !== null)
                @include('storefront.partials.bank-transfer-block', ['bank' => $bank])
            @endif
            <p class="sf-received-email">{{ __('storefront.received_limited_text') }}</p>
            <p class="sf-received-limited-account"><a href="{{ route('storefront.account') }}">{{ __('storefront.received_limited_account') }}</a></p>
        @endif
    </section>
@endsection
