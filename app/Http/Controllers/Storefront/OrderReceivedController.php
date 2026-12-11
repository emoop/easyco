<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Storefront\Orders\OrderReceivedReader;
use App\Storefront\Support\NotFoundResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

/**
 * GET /order/received/{orderNumber}?expires=...&signature=...  (route name `storefront.order.received`)
 *
 * The page a guest lands on after checkout, reached ONLY through the signed, temporary url (30 days) that
 * CheckoutController returns as `confirmation_url` (App\Storefront\Orders\OrderConfirmationUrl). The signature is checked
 * here, not by the framework's `signed` middleware, so that a bad or expired signature, a tampered number and an unknown
 * order all end in the storefront's own 404 (the same body, nothing says which): the framework would answer 403.
 * No session, no cookie. `Cache-Control: private, no-store`, noindex and `Referrer-Policy: no-referrer` (the url is the
 * key to the order and must never leak in a Referer): set by OrderReceivedHeaders on the route group.
 *
 * SEC-4b (owner decision): the whole order only within one hour of placement (OrderReceivedReader::FULL_DETAILS_SECONDS);
 * after that the same valid link shows only «Order No. N has been received.», a neutral sentence and a link to the account,
 * with no personal data, no lines and no totals. SEC-4b.1: while a bank transfer is still owed, the bank-transfer block stays
 * (holder, IBAN, reference = the order number, the amount due, the deadline) so the buyer can still pay; nothing else returns.
 * Headers unchanged (no-store, noindex, no-referrer).
 *
 * VIEW `storefront.order-received` receives EXACTLY:
 *   full        bool   whether the whole order is shown
 *   order       array  full: OrderReceivedReader::find()'s answer (raw plain text, amounts already formatted); otherwise ['number' => string]
 *   bank        ?array only when not full: the bank-transfer block (OrderReceivedReader::bank()'s shape) while the transfer is still owed, else null
 *   categories  []     (no menu: the page is a receipt)
 *   seo         array{title: string, description: string, canonical: null}
 */
final class OrderReceivedController extends Controller
{
    public function show(Request $request, string $orderNumber, OrderReceivedReader $reader): Response
    {
        if (! URL::hasValidSignature($request)) {
            return NotFoundResponse::make();
        }

        $page = $reader->forPage($orderNumber, now());

        if ($page === null) {
            return NotFoundResponse::make();
        }

        return response()->view('storefront.order-received', [
            'full' => $page['full'],
            'order' => $page['order'],
            'bank' => $page['bank'] ?? null,
            'categories' => [],
            'seo' => [
                'title' => __('storefront.received_title').' — '.\App\Settings\ShopName::current(),
                'description' => '',
                'canonical' => null,
            ],
        ]);
    }
}
