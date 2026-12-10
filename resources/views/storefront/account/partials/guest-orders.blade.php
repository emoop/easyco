{{-- SEC-4a.1: the guest orders placed with this account's email that the owner may add (GuestOrderAttacher::pendingFor()). Only the number, the date and the
     total: never the order's personal data. Each button is a small POST form with the CSRF token; `back` brings the customer back to this page. --}}
<section class="sf-acc-guest" aria-labelledby="sf-acc-guest-title" data-sf-guest-orders>
    <h2 class="sf-acc-guest-title" id="sf-acc-guest-title">{{ trans_choice('account_pages.guest_orders_title', count($rows), ['count' => count($rows)]) }}</h2>
    <ul class="sf-acc-guest-list">
        @foreach ($rows as $row)
            <li class="sf-acc-guest-row" data-sf-guest-order="{{ $row['number'] }}">
                <p class="sf-acc-guest-facts">
                    <span class="sf-acc-guest-number">№ {{ $row['number'] }}</span>
                    <span class="sf-acc-guest-date">{{ $row['date'] }}</span>
                    <span class="sf-acc-guest-total">{{ $row['total'] }}</span>
                </p>
                <div class="sf-acc-guest-actions">
                    <form method="post" action="{{ $row['add'] }}">
                        @csrf
                        <input type="hidden" name="back" value="{{ $back }}">
                        <button class="sf-acc-btn sf-acc-btn-primary" type="submit">{{ __('account_pages.guest_orders_add') }}<span class="sf-sr-only"> № {{ $row['number'] }}</span></button>
                    </form>
                    <form method="post" action="{{ $row['dismiss'] }}">
                        @csrf
                        <input type="hidden" name="back" value="{{ $back }}">
                        <button class="sf-acc-btn" type="submit">{{ __('account_pages.guest_orders_dismiss') }}<span class="sf-sr-only"> № {{ $row['number'] }}</span></button>
                    </form>
                </div>
            </li>
        @endforeach
    </ul>
</section>
