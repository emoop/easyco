@extends('storefront.layout')

@section('content')
    {{-- SEC-4a: «an order was placed with your email: is it yours?». Only the order number (the owner got it in the mail), never the order's personal data.
         A GET changes nothing (mail scanners open links): the button POSTs to this same address (no action attribute, so the signed parameters in the address
         go with it). --}}
    <section class="sf-account" data-sf-order-claim="{{ $state }}">
        <h1 class="sf-title sf-account-title">{{ $heading }}</h1>
        @if ($state === 'form')
            <p class="sf-account-intro">{{ __('order_claim.intro', ['number' => $orderNumber]) }}</p>
            <form class="sf-account-form" method="post">
                @csrf
                <button class="sf-place-order" type="submit">{{ __('order_claim.button') }}</button>
            </form>
            <p class="sf-account-intro">{{ __('order_claim.note') }}</p>
        @elseif ($state === 'done')
            <p class="sf-account-intro">{{ __('order_claim.done_text', ['number' => $orderNumber]) }}</p>
            <p class="sf-account-intro"><a href="{{ $orderUrl }}">{{ __('order_claim.view_order') }}</a></p>
        @else
            <p class="sf-account-intro">{{ __('order_claim.invalid_text') }}</p>
        @endif
    </section>
@endsection
