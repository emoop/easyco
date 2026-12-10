<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\GuestOrderAttacher;
use App\Storefront\Account\SafeRedirect;
use App\Storefront\Reader\CatalogReader;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Account\Security\SignedLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * SEC-4a (owner decision 2): `GET|POST /account/orders/claim?id=&expires=&signature=`, the link of the `account.order_claim` mail. A guest order placed
 * with the email of a verified account is attached to that account ONLY here, by its owner, logged in.
 *
 *  - Not logged in (or a stale session): the login, with this page (and its link) as the way back. Nothing is checked or told before that.
 *  - GET writes NOTHING (mail scanners open links): it asks «is this order yours?» with one button. POST attaches (GuestOrderAttacher::confirm(), once).
 *  - A bad, tampered or expired link, an unknown request, a request of ANOTHER account, one already used, an order no longer a guest order: ONE neutral
 *    page and one status (404), on GET and POST alike; nothing is written and nothing tells which it was.
 *
 * Inside the `/account` route group: the session and its CSRF token (the form carries it), the soft stale-session check, never cacheable, noindex.
 * The page shows the order number only (the owner got it in the mail), never the order's personal data.
 */
final class OrderClaimController extends Controller
{
    public function __construct(
        private readonly GuestOrderAttacher $attacher,
    ) {
    }

    public function show(Request $request, CatalogReader $reader): Response|RedirectResponse
    {
        $account = Auth::guard('customer')->user();

        if (! $account instanceof AccountModel) {
            return $this->toLogin($request);
        }

        $claim = $this->claim($request, $account);

        return $claim === null ? $this->page('invalid', null, $reader) : $this->page('form', (string) $claim->order_id, $reader);
    }

    public function confirm(Request $request, CatalogReader $reader): Response|RedirectResponse
    {
        $account = Auth::guard('customer')->user();

        if (! $account instanceof AccountModel) {
            return $this->toLogin($request);
        }

        $claim = $this->claim($request, $account);

        if ($claim === null || ! $this->attacher->confirm((string) $claim->id, $account)) {
            return $this->page('invalid', null, $reader);
        }

        return $this->page('done', (string) $claim->order_id, $reader);
    }

    /** the request of a valid link that THIS account may still confirm, else null */
    private function claim(Request $request, AccountModel $account): ?object
    {
        $id = $request->query('id');
        $expires = $request->query('expires');
        $signature = $request->query('signature');

        // a parameter sent as an array is not a string: the neutral page, never an error
        if (! is_string($id) || ! is_string($expires) || ! is_string($signature) || preg_match('/^[0-9]{1,18}$/', $id) !== 1
            || ! SignedLink::valid(GuestOrderAttacher::CLAIM_PURPOSE, $id, $expires, $signature)) {
            return null;
        }

        $row = DB::table('order_attach_requests')->where('id', (int) $id)->first();

        return $this->attacher->isOpenFor($row, $account) ? $row : null;
    }

    private function toLogin(Request $request): RedirectResponse
    {
        $path = SafeRedirect::path($request->getRequestUri());

        return redirect('/account/login?redirect='.str_replace('%2F', '/', rawurlencode($path)));
    }

    private function page(string $state, ?string $orderNumber, CatalogReader $reader): Response
    {
        $heading = (string) __('order_claim.'.match ($state) {
            'form' => 'title',
            'done' => 'done_title',
            default => 'invalid_title',
        });

        return response()->view('storefront.account.order-claim', [
            'state' => $state,
            'orderNumber' => $orderNumber,
            'orderUrl' => $orderNumber !== null ? route('storefront.account.order', ['number' => $orderNumber], false) : null,
            'heading' => $heading,
            'categories' => $reader->categoryTree(),
            'seo' => ['title' => $heading.' — '.\App\Settings\ShopName::current(), 'description' => '', 'canonical' => null],
        ], $state === 'invalid' ? 404 : 200);
    }
}
