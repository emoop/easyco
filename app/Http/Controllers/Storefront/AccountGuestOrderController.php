<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\GuestOrderAttacher;
use App\Storefront\Account\SafeRedirect;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * SEC-4a.1 (owner decision 2, reworked): the two buttons of the band on /account and /account/orders («Има N поръчки с вашия имейл, направени без вход.»).
 *
 *  - `POST /account/orders/guest/{number}/add`     «Добави към профила»: GuestOrderAttacher::add() — once, only for this account's own pending row, only
 *                                                   while the order is still a guest order whose email key is the account's;
 *  - `POST /account/orders/guest/{number}/dismiss` «Не е моя»: GuestOrderAttacher::dismiss() — hidden from this account for good, it stays a guest order.
 *
 * Inside the `/account` route group: the session and its CSRF token (the forms carry it), the soft stale-session check, never cacheable. A guest goes to the
 * login. Back to the page the band was on (a closed list: the dashboard or the orders list) with a notice from the closed list of AccountAreaController.
 * Another account's order, an unknown number, an already added or dismissed one: the same «could not be added» notice, nothing written.
 */
final class AccountGuestOrderController extends Controller
{
    public function __construct(
        private readonly GuestOrderAttacher $attacher,
    ) {
    }

    public function add(Request $request, string $number): RedirectResponse
    {
        $account = Auth::guard('customer')->user();

        if (! $account instanceof AccountModel) {
            return $this->toLogin();
        }

        $done = preg_match('/^[0-9]{1,18}$/', $number) === 1 && $this->attacher->add($number, $account);

        return $this->back($request, $done ? 'guest-order-added' : 'guest-order-refused');
    }

    public function dismiss(Request $request, string $number): RedirectResponse
    {
        $account = Auth::guard('customer')->user();

        if (! $account instanceof AccountModel) {
            return $this->toLogin();
        }

        $done = preg_match('/^[0-9]{1,18}$/', $number) === 1 && $this->attacher->dismiss($number, $account);

        return $this->back($request, $done ? 'guest-order-dismissed' : 'guest-order-refused');
    }

    private function back(Request $request, string $notice): RedirectResponse
    {
        $route = $request->input('back') === 'orders' ? 'storefront.account.orders' : 'storefront.account';

        return redirect(route($route, [], false).'?notice='.$notice);
    }

    private function toLogin(): RedirectResponse
    {
        return redirect('/account/login?redirect='.rawurlencode(SafeRedirect::DEFAULT));
    }
}
