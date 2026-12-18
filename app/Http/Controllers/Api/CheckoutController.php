<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Rules\KnownCountryCode;
use App\Rules\PlainMultilineText;
use App\Rules\PlainText;
use App\Rules\ValidEmailAddress;
use App\Rules\ValidPhone;
use App\Rules\ValidPostalCode;
use App\Services\PhoneNumbers;
use App\Services\PostalCodes;
use App\Services\CheckoutInput;
use App\Services\CheckoutOrchestrator;
use App\Services\CheckoutResult;
use App\Services\Exceptions\AddressIncompleteForCheckoutException;
use App\Services\Exceptions\AddressNotFoundForCheckoutException;
use App\Services\Exceptions\CartLineNotPurchasableException;
use App\Services\Exceptions\CartNotFoundForCheckoutException;
use App\Services\Exceptions\CheckoutCurrencyMismatchException;
use App\Services\CheckoutRequestFacts;
use App\Services\Exceptions\EmptyCartException;
use App\Services\Exceptions\InvoiceDetailsInvalidException;
use App\Services\InvoiceRequestChecker;
use App\Settings\InvoiceSettings;
use App\Services\Exceptions\PromotionNoLongerValidException;
use App\Services\Exceptions\SaleLineOrderReconciliationException;
use App\Services\Exceptions\UnknownPaymentMethodException;
use App\Services\Exceptions\ZeroTotalException;
use App\Services\ShippingRefusal;
use App\Services\ShippingRefusalReason;
use App\Services\PaymentMethodAdapterResolver;
use App\Settings\StoreLocale;
use EasyCo\Address\Enums\AddressDeliveryType;
use EasyCo\Values\EmailAddress;
use EasyCo\Inventory\Exceptions\InsufficientStockException;
use EasyCo\OperationalSales\Contracts\TransactionRepository;
use EasyCo\OperationalSales\SaleLine;
use EasyCo\Order\Order;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Exceptions\PriceNotConfiguredException;
use EasyCo\Pricing\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * The Checkout HTTP surface — the final piece over checkout-domain-
 * design.md, now that CheckoutOrchestrator (domain assembly) is complete.
 * No new domain logic lives here: validate input, resolve the current
 * cart exactly the way CartController already does, call place(), map
 * its documented exceptions onto clean HTTP responses.
 *
 * Available to guests AND logged-in customers alike (§8.1) — this route
 * is deliberately NOT behind auth:customer, mirroring
 * AddressController::store()'s own "works for either" posture.
 */
class CheckoutController extends Controller
{
    public function __construct(
        private readonly CheckoutOrchestrator $orchestrator,
        private readonly PaymentMethodAdapterResolver $adapterResolver,
        private readonly TransactionRepository $transactions,
        private readonly StoreLocale $storeLocale,
        private readonly \App\Settings\CheckoutFormSettings $formSettings,
        private readonly InvoiceSettings $invoiceSettings,
        private readonly InvoiceRequestChecker $invoiceChecker,
        private readonly \App\Couriers\PickupPointChoice $pickupChoice,
    ) {
    }

    /**
     * IMPORTANT — the replay case: when the orchestrator reports
     * isAlreadyPlaced() === true, this still returns 201 with the same
     * order body, never an error. A double-clicked "Pay" button is a
     * successful, idempotent outcome (checkout-domain-design.md §6),
     * not a failure — do not "fix" this into a 409 later.
     *
     * THE STORE'S LOCALE (stage 4c, B3): the `api` group never applies it, so every
     * message this endpoint produces — validation errors included — would come out in
     * the app locale. It is set here for the request from StoreLocale::current() and
     * restored afterwards, exactly as ShippingQuoteController does.
     */
    public function store(Request $request): JsonResponse
    {
        $previous = App::getLocale();
        App::setLocale($this->storeLocale->current());

        try {
            return $this->respond($request);
        } finally {
            App::setLocale($previous);
        }
    }

    private function respond(Request $request): JsonResponse
    {
        // The submitted country is trimmed and uppercased before validation, then
        // checked against the country list for BOTH delivery types (the domain
        // checks the shape only).
        if ($request->has('country')) {
            $request->merge(['country' => KnownCountryCode::normalize($request->input('country'))]);
        }

        // A JSON number is a fine method id; the rules below want a string.
        if (is_int($request->input('shipping_method_id'))) {
            $request->merge(['shipping_method_id' => (string) $request->input('shipping_method_id')]);
        }

        // THE INVOICE (order-context-design.md 9.3, 9.5, 9.7): a request for one while the shop offers none is refused FIRST, with its own
        // reason, whatever else the block holds. The invoice country is normalised like the delivery country.
        $invoiceSent = is_array($request->input('invoice')) ? $request->input('invoice') !== [] : $request->input('invoice') !== null;

        if ($invoiceSent && ! $this->invoiceSettings->enabled()) {
            return $this->refusal('invoice_not_supported', 422);
        }

        if (is_array($request->input('invoice')) && array_key_exists('country', $request->input('invoice'))) {
            $request->merge(['invoice' => array_merge($request->input('invoice'), ['country' => KnownCountryCode::normalize($request->input('invoice')['country'])])]);
        }

        // P8d: the honeypot (a filled field: `log` mode logs and goes on, `block` mode answers the form's own generic validation error and writes nothing)
        \App\Security\Honeypot::check($request, 'checkout', 'email');

        // ACC-3c: a logged-in customer's order email is ALWAYS the account's own, taken here on the server: whatever `email` the request
        // carries is overwritten (never trusted). A request that arrives as a guest keeps what it sent (or lacks it: the usual 422).
        $account = Auth::guard('customer')->user();

        if ($account !== null) {
            $request->merge(['email' => (string) $account->email]);
        }

        // ACC-3c: the optional delivery-mails recipient: trimmed and lower-cased here (a blank one is none); the rules below judge the rest.
        if (is_string($request->input('recipient_email'))) {
            $recipient = EmailAddress::normalise($request->input('recipient_email'));
            $request->merge(['recipient_email' => $recipient === '' ? null : $recipient]);
        }

        $terms = $this->formSettings->termsRequired();

        $validated = $request->validate($this->validationRules() + $this->choiceRules($terms) + $this->invoiceRules(), [
            'country.required_without' => __('delivery.country.required'),
            'postal_code.required_if' => __('storefront.checkout_postal_code_required'),
        ]);

        // COUR-2a.5: a SAVED street address goes out as `address_id`, so the rule above never sees its postcode. One saved before the postcode became
        // required may have none: refused here the same way (a field error on `postal_code`), before anything is written. Another account's address
        // or an unknown id is left to the orchestrator's own 404.
        $saved = null;

        if ($account !== null && isset($validated['address_id'])) {
            $saved = app(\EasyCo\Address\Contracts\AddressRepository::class)->findById((string) $validated['address_id']);

            if ($saved !== null && $saved->accountId() === (string) $account->getAuthIdentifier() && $saved->deliveryType() === AddressDeliveryType::STREET_ADDRESS && trim((string) $saved->postalCode()) === '') {
                throw ValidationException::withMessages(['postal_code' => [__('storefront.checkout_postal_code_required')]]);
            }

            // VAL-3b: the saved address is judged by the SAME rule as a typed one (an address saved before the rule, or one whose country was never set, may not pass any more). A field
            // refusal on `postal_code` that asks for the address to be corrected; nothing is written, and nothing is changed in the address book.
            if ($saved !== null && $saved->accountId() === (string) $account->getAuthIdentifier() && $saved->deliveryType() === AddressDeliveryType::STREET_ADDRESS
                && ! PostalCodes::isValid((string) $saved->postalCode(), $saved->country())) {
                throw ValidationException::withMessages(['postal_code' => [__('storefront.checkout_saved_postal_code_invalid')]]);
            }
        }

        // VAL-3b: a typed postcode is kept in its one normal form («1 000» is «1000», «sw1a 1aa» is «SW1A 1AA»); the rule has just judged it against the delivery country.
        if (isset($validated['postal_code']) && trim((string) $validated['postal_code']) !== '') {
            $validated['postal_code'] = PostalCodes::normalised($validated['postal_code'], $validated['country'] ?? null);
        }

        if (isset($validated['invoice']['postal_code']) && trim((string) $validated['invoice']['postal_code']) !== '') {
            $validated['invoice']['postal_code'] = PostalCodes::normalised($validated['invoice']['postal_code'], $validated['invoice']['country'] ?? null);
        }

        // Stored as E.164 (stage PH-1): ValidPhone has just judged the number against the delivery country (the saved address's own with `address_id`).
        $validated['phone'] = PhoneNumbers::e164($validated['phone'], $validated['country'] ?? null) ?? $validated['phone'];

        // VAL-3: with `address_id` the order takes the SAVED address's phone, in E.164 (the orchestrator builds the order from the address): what was typed is not kept
        // raw next to it, so the promotion identity, the block check and the order's own key are all made from the one number.
        if ($saved !== null && $saved->accountId() === (string) $account?->getAuthIdentifier()) {
            $validated['phone'] = PhoneNumbers::e164($saved->phone(), $saved->country()) ?? $saved->phone();
        }

        // THE TERMS (checkout form v2, section 6.3; order-context-design.md 9.1 and 9.7). Asked only when the merchant has them ON and a URL
        // to read them at; then an acceptance and the version the page displayed are REQUIRED, with their own machine reasons (a translated
        // sentence for the person, the English `message` for the sandbox). When they are off the two fields are PROHIBITED by the rules above
        // (a client cannot record an acceptance of terms the shop does not show). The version must be the CURRENT one: terms edited while the
        // customer filled in the form are refused, never silently recorded as accepted.
        $termsVersion = null;

        if ($terms) {
            if (filter_var($request->input('terms_accepted'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true) {
                return $this->refusal('terms_not_accepted', 422);
            }

            $shown = $request->input('terms_version');

            if (! is_string($shown) || $shown !== $this->formSettings->currentTermsVersion()) {
                return $this->refusal('terms_version_changed', 422);
            }

            $termsVersion = $shown;
        }

        // The invoice block, judged against the merchant's per-country rules BEFORE anything is written: a refusal names the field and quotes
        // the label the merchant configured for that country.
        $invoice = null;

        if (isset($validated['invoice']) && is_array($validated['invoice']) && $validated['invoice'] !== []) {
            try {
                $invoice = $this->invoiceChecker->check($validated['invoice']);
            } catch (InvoiceDetailsInvalidException $e) {
                return $this->invoiceRefusal($e);
            }
        }

        // THE CART TO CHECK OUT IS THE ONE THE PAGE DISPLAYED, AND IT IS REQUIRED
        // (cart-domain-design.md §14.2). The server deliberately no longer resolves
        // "the current cart" for this request: a claimed cart is nobody's current
        // cart any more, and only the client can name the cart it is confirming —
        // which is what keeps a replay answerable. Unknown, not-yours and
        // someone-else's-cart all come back from the orchestrator as the same clean
        // 404; a request without the field is a 422 from the rules above.

        // Validated BEFORE Phase 1 runs at all, deliberately duplicating
        // the orchestrator's own UnknownPaymentMethodException throw
        // site rather than relying on it: Phase 2 (the actual charge)
        // runs AFTER Phase 1 has committed, so an unknown method
        // discovered only inside place() would leave a real Order with
        // no charge attempted and a claimed cart. Failing here, before
        // place() is ever called, makes the whole request a clean no-op the
        // customer can simply retry with a valid method.
        try {
            $this->adapterResolver->resolve($validated['payment_method']);
        } catch (UnknownPaymentMethodException) {
            return $this->refusal('unknown_payment_method', 422);
        }

        // COUR-2a: a point chosen from the courier's list is judged HERE, against our own table, before anything is written. A refusal is a
        // 422 field error on the picker, no order and no payment are created and the cart stays.
        $pickupPoint = null;

        if (($validated['delivery_type'] ?? null) === 'pickup_point' && ! isset($validated['address_id'])) {
            $carrier = $this->pickupChoice->pickerCarrier($validated['shipping_method_id'] ?? null);

            // SEC-1: while the list applies (the courier is on and has points) a typed point is NOT accepted: the picker must be answered.
            // `pickup_point_manual` is honoured only when the list is genuinely unavailable (the branch below).
            if ($carrier !== null) {
                $pickupPoint = isset($validated['pickup_point_id'])
                    ? $this->pickupChoice->resolve($carrier, $validated['shipping_method_id'] ?? null, (int) $validated['pickup_point_id'], $validated['pickup_point_kind'] ?? null)
                    : null;

                if ($pickupPoint === null) {
                    // nothing was chosen at all (no id, no typed text): say so at the picker; an id that cannot be used is «not available any more»
                    $nothingChosen = ! isset($validated['pickup_point_id']) && trim((string) ($validated['pickup_point_address'] ?? '')) === '';

                    throw ValidationException::withMessages(['pickup_point_id' => [__($nothingChosen ? 'checkout.pickup.choose' : 'checkout.pickup.unavailable_choice')]]);
                }

                // What the order records about the point is OURS, read from our table just now; the courier's code is the method's.
                $validated['carrier_code'] = $pickupPoint['carrier_code'];
                $validated['pickup_point_reference'] = $pickupPoint['external_ref'];
                $validated['pickup_point_name'] = $pickupPoint['name'];
                $validated['pickup_point_address'] = $pickupPoint['address_line'];
                $validated['pickup_point_kind'] = $pickupPoint['kind'];
                // SEC-1: the settlement is the POINT's (our table), never the client's: shipping is priced for it, and a quote taken for
                // another settlement is refused by the shipping resolver (method unavailable / price changed).
                $validated['settlement'] = $pickupPoint['settlement_name'];
            } elseif ($carrier === null && trim((string) ($validated['pickup_point_address'] ?? '')) === '') {
                // COUR-2a.1: no list applies (the courier is off, its points are gone, or the method has none) and nothing was typed: an id alone
                // never places an order without a point. The page re-quotes and shows the free-text field.
                throw ValidationException::withMessages(['pickup_point_id' => [__('checkout.pickup.unavailable_choice')]]);
            }

            // SEC-1: a typed point (no list applies): the courier is the method's, never the client's; for a method WITH a courier code the kind
            // is the method's too (unspecified when it serves several, priced as the dearest). A method without a courier code keeps the kind the
            // customer chose (quote and checkout agree). What the customer typed stays only in the free text.
            if ($pickupPoint === null) {
                $facts = $this->pickupChoice->typedPointFacts($validated['shipping_method_id'] ?? null);
                $validated['carrier_code'] = $facts['carrier_code'];

                if (array_key_exists('kind', $facts)) {
                    $validated['pickup_point_kind'] = $facts['kind'];
                }
            }
        }

        $consent = $this->formSettings->newsletterEnabled() && isset($validated['marketing_consent']) ? (bool) $validated['marketing_consent'] : null;

        // acc-4-gdpr-design.md D6 (VAL-3): a person on the suppression list (email or phone, the phone keyed in the country it is delivered to) is added to no audience
        // by a tick at checkout: the consent is recorded as not given, whatever was ticked, and the form says nothing about it.
        if ($consent === true && $this->isSuppressed($validated['email'], $validated['phone'], $validated['country'] ?? $saved?->country())) {
            $consent = false;
        }

        $accountId = Auth::guard('customer')->check() ? (string) Auth::guard('customer')->id() : null;

        $input = new CheckoutInput(
            cartId: (string) $validated['cart_id'],
            email: $validated['email'],
            recipientFirstName: $validated['recipient_first_name'],
            recipientLastName: $validated['recipient_last_name'],
            phone: $validated['phone'],
            paymentMethod: $validated['payment_method'],
            accountId: $accountId,
            guestCartToken: $accountId === null ? $this->guestToken($request, (string) $validated['cart_id']) : null,
            addressId: $validated['address_id'] ?? null,
            deliveryType: isset($validated['delivery_type']) ? AddressDeliveryType::from($validated['delivery_type']) : null,
            country: $validated['country'] ?? null,
            city: $validated['city'] ?? null,
            postalCode: $validated['postal_code'] ?? null,
            addressLine1: $validated['address_line_1'] ?? null,
            addressLine2: $validated['address_line_2'] ?? null,
            carrierCode: $validated['carrier_code'] ?? null,
            pickupPointReference: $validated['pickup_point_reference'] ?? null,
            settlement: $validated['settlement'] ?? null,
            shippingMethodId: $validated['shipping_method_id'] ?? null,
            quoteHandle: $validated['quote_handle'] ?? null,
            expectedShippingMinor: isset($validated['expected_shipping_minor']) ? (int) $validated['expected_shipping_minor'] : null,
            pickupPointName: $validated['pickup_point_name'] ?? null,
            pickupPointAddress: $validated['pickup_point_address'] ?? null,
            pickupPointKind: $validated['pickup_point_kind'] ?? null,
            region: $validated['region'] ?? null,
            customerNote: $validated['customer_note'] ?? null,
            termsVersion: $termsVersion,
            confirmationRequested: isset($validated['confirmation_requested']) ? (bool) $validated['confirmation_requested'] : null,
            // The two optional choices are recorded only when the merchant shows them (a client cannot answer a question the shop did not ask);
            // when shown and not sent they stay NULL: "not answered".
            callBeforeShipping: $this->formSettings->callBeforeShippingEnabled() && isset($validated['call_before_shipping']) ? (bool) $validated['call_before_shipping'] : null,
            marketingConsent: $consent,
            // THE SENTENCE IS THE SERVER'S, in the store's language (the locale set for this request): the client never supplies it.
            marketingConsentText: $consent === true ? (string) __('checkout.marketing_consent_text') : null,
            // The request's own facts, read HERE from the request and never from the body (the client address is the client's only when the
            // deployment names its proxies, config/trustedproxy.php), and the validated invoice.
            requestFacts: new CheckoutRequestFacts($request->ip(), $request->userAgent()),
            invoice: $invoice,
            recipientEmail: $validated['recipient_email'] ?? null,
            pickupPoint: $pickupPoint,
        );

        // Each refusal is caught by type and answered with a stable `reason` and a FIXED,
        // translated sentence (lang/{en,bg}/checkout.php): no exception message and no
        // customer-typed id is ever echoed. Every one of them leaves the cart untouched and
        // writes nothing (Phase 1 is a single transaction that rolled back, or never started).
        try {
            $result = $this->orchestrator->place($input, self::placementTime());

            if ($accountId === null) {
                $this->rotateGuestCart($request, $input, $result);
            }

            return $this->placedResponse($result);
        } catch (ShippingRefusal $e) {
            return $this->shippingRefusal($e);
        } catch (EmptyCartException) {
            return $this->refusal('empty_cart', 422);
        } catch (PromotionNoLongerValidException) {
            return $this->refusal('promotion_no_longer_valid', 422);
        } catch (ZeroTotalException) {
            return $this->refusal('zero_total', 422);
        } catch (CheckoutCurrencyMismatchException) {
            return $this->refusal('currency_mismatch', 422);
        } catch (InsufficientStockException) {
            // 409, not 422 — the request was well-formed, the world
            // changed underneath it.
            return $this->refusal('insufficient_stock', 409);
        } catch (PriceNotConfiguredException) {
            return $this->refusal('price_not_available', 409);
        } catch (CartLineNotPurchasableException) {
            // SEC-2: a line's product was archived or made draft since it was added. The existing retryable «your cart
            // changed» answer: the storefront reloads the cart, which shows the line as no longer available. Nothing was written.
            return $this->refusal('checkout_state_changed', 409);
        } catch (SaleLineOrderReconciliationException $e) {
            // The cart's lines no longer add up to the order built from them: the state moved under the request.
            $this->logFailure('checkout.state_changed', $input, $e);

            return $this->refusal('checkout_state_changed', 409);
        } catch (AddressNotFoundForCheckoutException) {
            // 404, not 403 — the posture that exception's own docblock
            // documents; never "improved" to reveal existence.
            return $this->refusal('address_not_found', 404, withReason: false);
        } catch (AddressIncompleteForCheckoutException $e) {
            // A historical saved address without a country: the customer must
            // update it. Nothing was written and the cart is untouched.
            return response()->json([
                'message' => $e->getMessage(),
                'reason' => 'address_incomplete',
            ], 422);
        } catch (\App\Services\Exceptions\PaymentMethodUnavailableException) {
            return $this->refusal('payment_method_unavailable', 422);
        } catch (\App\Services\Exceptions\PaymentMethodBlockedException) {
            // A block on the IP, the phone or the email (cod-protection-design.md 4): ONE neutral answer that names neither the identifier nor which
            // of the three matched, so the list of blocks cannot be probed. Nothing was written.
            return $this->refusal('payment_method_blocked', 422);
        } catch (UnknownPaymentMethodException) {
            // Unreachable via this controller now that the pre-check above rejects an unknown
            // method before place() is ever called; kept as belt-and-braces.
            return $this->refusal('unknown_payment_method', 422);
        } catch (CartNotFoundForCheckoutException) {
            return $this->refusal('cart_not_found', 404, withReason: false);
        } catch (InvalidArgumentException $e) {
            // A domain invariant tripped by something the request carried (a guest naming a saved address, a
            // value an Address refuses, ...). The real message is for the log, with the cart id; the customer
            // gets one generic sentence.
            $this->logFailure('checkout.invalid', $input, $e, withMessage: true);

            return $this->refusal('checkout_invalid', 422);
        } catch (ValidationException $e) {
            // The merchant's region rule (checkout RN-1) refused the typed address before anything was written: the usual 422 field error.
            throw $e;
        } catch (Throwable $e) {
            // Anything unforeseen: a JSON body in the store language, never a stack trace (APP_DEBUG or not).
            // The cart is kept; a retry is safe (a placed order replays).
            $this->logFailure('checkout.failed', $input, $e);

            return $this->refusal('checkout_failed', 500);
        }
    }

    /**
     * The rules of the form's optional choices and of the terms (checkout form v2, C1d-B), which depend on the merchant's settings.
     *
     * @return array<string, mixed>
     */
    private function choiceRules(bool $terms): array
    {
        return [
            // The terms: when asked, checked by hand above (a refusal with its own `reason`); when not asked, PROHIBITED.
            ...($terms ? [] : ['terms_accepted' => 'prohibited', 'terms_version' => 'prohibited']),
            // Ignored (not an error) while the merchant does not show them; read only when shown.
            'call_before_shipping' => 'sometimes|boolean',
            'marketing_consent' => 'sometimes|boolean',
            // API callers only (the storefront never sends it, D12): stored as sent, NULL when absent.
            'confirmation_requested' => 'sometimes|boolean',
        ];
    }

    /**
     * The rules of the invoice block (order-context-design.md 9.5): the SHAPE only. What depends on the merchant's per-country rules
     * (a company's tax id, its format, the registration number) is judged afterwards by InvoiceRequestChecker, with its own refusal.
     * Every text field also carries PlainText (no control or bidirectional character).
     *
     * @return array<string, mixed>
     */
    private function invoiceRules(): array
    {
        return [
            'invoice' => ['sometimes', 'nullable', 'array'],
            'invoice.recipient_type' => ['required_with:invoice', 'string', 'in:company,individual'],
            'invoice.legal_name' => ['required_with:invoice', 'string', 'max:255', new PlainText()],
            'invoice.tax_id' => ['nullable', 'string', 'max:64', new PlainText()],
            'invoice.company_registration_number' => ['nullable', 'string', 'max:64', new PlainText()],
            'invoice.representative' => ['nullable', 'string', 'max:255', new PlainText()],
            'invoice.country' => ['required_with:invoice', 'string', new KnownCountryCode('delivery.country.invalid')],
            'invoice.city' => ['required_with:invoice', 'string', 'max:128', new PlainText()],
            'invoice.postal_code' => ['required_with:invoice', 'string', 'max:32', new PlainText(), new ValidPostalCode('invoice.country')],
            'invoice.address_line_1' => ['required_with:invoice', 'string', 'max:255', new PlainText()],
            'invoice.address_line_2' => ['nullable', 'string', 'max:255', new PlainText()],
            'invoice.email' => ['nullable', 'string', new ValidEmailAddress()],
        ];
    }

    /** `invoice_details_invalid` (422): the stable reason, the sentence that names the field by its configured label, and the field as a Laravel-style error. */
    private function invoiceRefusal(InvoiceDetailsInvalidException $e): JsonResponse
    {
        return response()->json([
            'message' => $e->sentence,
            'reason' => 'invoice_details_invalid',
            'field' => $e->field,
            'errors' => [$e->field => [$e->sentence]],
        ], 422);
    }

    /** SEC-3: the session key that remembers a guest's just-placed cart, for a replay from THIS session within the window. */
    private const PLACED_GUEST_CART = 'checkout.placed_guest_cart';

    /**
     * SEC-3: the token a guest checkout is matched with. The session's live `cart_token`, except for a replay of the cart this
     * session has just bought: after a successful order the token is forgotten (rotateGuestCart()), so the bought cart's token is
     * taken from the session's own record of it, and only while the replay window is open. Another session has no such record,
     * and a later request finds it expired: both are answered like an unknown cart.
     */
    private function guestToken(Request $request, string $cartId): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $session = $request->session();
        $placed = $session->get(self::PLACED_GUEST_CART);

        if (is_array($placed)) {
            $open = now()->getTimestamp() - (int) ($placed['at'] ?? 0) <= CheckoutOrchestrator::GUEST_REPLAY_WINDOW_SECONDS;

            if (! $open) {
                $session->forget(self::PLACED_GUEST_CART);
            } elseif (($placed['cart_id'] ?? null) === $cartId && is_string($placed['token'] ?? null)) {
                return $placed['token'];
            }
        }

        $token = $session->get('cart_token');

        return is_string($token) ? $token : null;
    }

    /**
     * SEC-3 (review finding 4): after a guest's order (or its replay) the guest's cart identity is ROTATED: the session forgets the
     * bought cart's token, so `cart.cookie:passive` deletes the long-lived `easyco_cart` cookie on this very response, and the next
     * cart in this browser is a new cart with a NEW token. The session keeps only a short record (cart id, token, placement time)
     * that lets a double click or a lost answer be replayed from THIS session within the window. A token that is not the bought
     * cart's (the visitor already started a new cart) is left alone. Never for an account: its cart is keyed by the account.
     */
    private function rotateGuestCart(Request $request, CheckoutInput $input, CheckoutResult $result): void
    {
        if (! $request->hasSession() || $input->guestCartToken === null) {
            return;
        }

        $session = $request->session();

        if ($session->get('cart_token') === $input->guestCartToken) {
            $session->forget('cart_token');
        }

        $session->put(self::PLACED_GUEST_CART, [
            'cart_id' => $input->cartId,
            'token' => $input->guestCartToken,
            'at' => $result->order()->placedAt()->getTimestamp(),
        ]);
    }

    /**
     * The 201: the order, its payment as the database holds it, and the "needs attention" sentence when the payment step failed.
     *
     * SEC-3: a REPLAY answers the order NUMBER and the confirmation url only (the storefront needs nothing else to land on the
     * confirmation page): never the name, phone, email, address, note, lines, shipping or payment. Whoever replays is, at best,
     * the same session within minutes; the first answer already carried the order.
     */
    private function placedResponse(CheckoutResult $result): JsonResponse
    {
        if ($result->isAlreadyPlaced()) {
            return response()->json([
                'order' => ['id' => $result->order()->id()],
                'already_placed' => true,
                'confirmation_url' => app(\App\Storefront\Orders\OrderConfirmationUrl::class)->forOrder((string) $result->order()->id()),
            ], 201);
        }

        // SEC-4a (owner decision 2): a GUEST order placed with the email of a VERIFIED account is NOT attached any more: the owner is asked by mail
        // and the order is attached only when they confirm, logged in (GuestOrderAttacher). Never throws, and the answer below is the same either way.
        if (! $result->isAlreadyPlaced() && $result->order()->accountId() === null) {
            app(\App\Services\GuestOrderAttacher::class)->afterGuestPlacement((string) $result->order()->id(), $result->order()->email());
        }

        $body = [
            'order' => $this->orderToArray($result->order()),
            'shipping' => $this->shippingToArray($result->order()),
            'payment' => $result->payment() !== null ? $this->paymentToArray($result->payment()) : null,
            'already_placed' => $result->isAlreadyPlaced(),
            // The signed, temporary url of the order-received page (storefront-design.md §2.10): a replay gets one too.
            'confirmation_url' => app(\App\Storefront\Orders\OrderConfirmationUrl::class)->forOrder((string) $result->order()->id()),
        ];

        if ($result->paymentNeedsAttention()) {
            $body['message'] = __('checkout.payment_needs_attention');
        }

        return response()->json($body, 201);
    }

    /**
     * The shipping facts the order stored at placement (stage 4e), read from the ORDER only — never from the method row,
     * which may have changed or gone — and identical on a replay. Null for an order placed before shipping existed.
     *
     * @return array<string, mixed>|null
     */
    private function shippingToArray(Order $order): ?array
    {
        if ($order->shippingMethodName() === null) {
            return null;
        }

        return [
            'method_id' => $order->shippingMethodCode(),
            'method_name' => $order->shippingMethodName(),
            'courier' => $order->shippingCourier(),
            'delivery_type' => $order->shippingDeliveryType(),
            'service_code' => $order->shippingServiceCode(),
            'amount_minor' => $order->shipping()->minorValue(),
            'currency' => $order->shipping()->currency()->code(),
        ];
    }

    /**
     * A shipping refusal (stage 4e): the stable `reason` is the API code, the sentence is fixed and translated (nothing
     * the customer typed, nothing from the exception), and price_changed also carries the new figure in the quote API's
     * `{minor, currency}` shape under `price`.
     */
    private function shippingRefusal(ShippingRefusal $e): JsonResponse
    {
        $status = match ($e->reason) {
            ShippingRefusalReason::REQUIRED, ShippingRefusalReason::INVALID, ShippingRefusalReason::PICKUP_MISMATCH => 422,
            ShippingRefusalReason::METHOD_UNAVAILABLE, ShippingRefusalReason::QUOTE_EXPIRED, ShippingRefusalReason::PRICE_CHANGED => 409,
        };

        $body = ['message' => __('checkout.'.$e->reason->value), 'reason' => $e->reason->value];

        if ($e->reason === ShippingRefusalReason::PRICE_CHANGED && $e->newAmount() !== null) {
            $body['price'] = $this->moneyToArray($e->newAmount());
        }

        return response()->json($body, $status);
    }

    /** `{message, reason}` with the fixed translated sentence for the reason; the 404s keep their historical `{message}` shape. */
    private function refusal(string $reason, int $status, bool $withReason = true): JsonResponse
    {
        $body = ['message' => __('checkout.'.$reason)];

        if ($withReason) {
            $body['reason'] = $reason;
        }

        return response()->json($body, $status);
    }

    /** The cart id and the exception class always; the exception's own message only where the caller asks (never card or customer data by design). */
    private function logFailure(string $event, CheckoutInput $input, Throwable $e, bool $withMessage = false): void
    {
        $context = ['cart_id' => $input->cartId, 'exception' => $e::class];

        if ($withMessage) {
            $context['message'] = $e->getMessage();
        }

        Log::error($event, $context);
    }

    // findCurrentCart() used to live here, and is deliberately GONE rather than
    // merely unused: resolving "the current cart" for a checkout is exactly what the
    // after-checkout fix removed (cart-domain-design.md §14.2). After a claim, the
    // cart being confirmed is nobody's current cart, and only the client can name it.
    // The identity this request DOES need — the account, or the session's own guest
    // token — is read in store() and handed to the orchestrator, which is where both
    // the claim and the live cart are checked against it.

    /**
     * The method has a list of the courier's points and the page did not switch to the free-text field: the customer chooses a point (its id), they do not type
     * one, so the free-text field is not asked for (a missing choice is answered at the picker, field `pickup_point_id`).
     */
    private function listApplies(): bool
    {
        // SEC-1: `pickup_point_manual` no longer switches the list off: while it applies, the picker is what is answered
        return $this->pickupChoice->pickerCarrier(request()->input('shipping_method_id')) !== null;
    }

    /**
     * The address fields are only required when NO address_id is given.
     *
     * NOTE ON prohibited_with: verified against this project's actual
     * installed Laravel version (13.17) — vendor/laravel/framework's
     * ValidatesAttributes has no validateProhibitedWith() method, so
     * "prohibited_with" is not a real rule here despite one stray
     * docblock reference to it elsewhere in the framework. The genuinely
     * existing inverse-direction rule is `prohibits`: declared on
     * address_id itself, it fails validation if address_id is present
     * together with any of the listed delivery/address fields —
     * achieving exactly the "address_id excludes the new-address fields"
     * requirement with a rule that actually exists.
     *
     * Otherwise mirrors AddressController::validationRules()'s exact
     * required_if/prohibited_if delivery-type conditional shape.
     *
     * The address and contact fields also carry the two input-hardening rules
     * this layer owns: max:255 (max:32 for the phone, see its own note) so a
     * value wider than its column is a 422 field error rather than a 500 from
     * MySQL, and PlainText so a control character or a bidirectional
     * formatting character is refused instead of stored.
     *
     * @return array<string, mixed>
     */
    private function validationRules(): array
    {
        return [
            // REQUIRED, not optional — cart-domain-design.md §14.2: the cart the page
            // displayed is the only thing that can answer a replay after the claim has
            // taken that cart out of "the current cart" for this identity.
            // max:255 is an echoed-id ceiling, not a column width: carts.id is a
            // bigint, so no id can ever come close to it — the bound exists so a
            // body carrying a kilobyte where an id belongs is a 422 field error
            // instead of a lookup of it.
            'cart_id' => 'required|string|max:255',
            // VAL-3: the one email rule (EmailAddress: valid, at most 254 characters = the RFC 5321 path limit).
            'email' => ['required', 'string', new ValidEmailAddress()],
            // ACC-3c: optional, a valid email of at most 254 characters (the column), plain text; equal to the buyer's address it is stored as NULL by the order itself.
            'recipient_email' => ['nullable', 'string', new ValidEmailAddress(), new PlainText()],
            // The recipient's name is TWO fields (checkout form v2, section 2.4). A client that still sends `recipient_name` alone gets
            // the two `required` errors: the old field is not in the rules.
            'recipient_first_name' => ['required', 'string', 'max:100', new PlainText()],
            'recipient_last_name' => ['required', 'string', 'max:100', new PlainText()],
            // Judged by the rules of the DELIVERY country (ValidPhone, stage PH-1; with `address_id` the saved address's country) and stored as
            // E.164; max:32 only guards the raw input.
            'phone' => ['required', 'string', 'max:32', new PlainText(), new ValidPhone('country', 'address_id', mobileOnly: $this->formSettings->phoneMobileOnly())],
            // Stored in payments.method (varchar(255)) by the orchestrator, and
            // resolved against a payment adapter above: max:255 keeps an
            // overlong value a 422 field error rather than a 500 from MySQL.
            'payment_method' => 'required|string|max:255',
            'address_id' => 'nullable|string|prohibits:delivery_type,country,city,postal_code,address_line_1,address_line_2,carrier_code,pickup_point_reference,pickup_point_kind,pickup_point_id,pickup_point_manual,settlement,region',
            'delivery_type' => 'required_without:address_id|in:street_address,pickup_point',
            // Required whenever the address is typed fresh, for BOTH delivery types (owner
            // decision D1). With address_id the saved address's own country is used and the
            // `prohibits` on address_id refuses a second one.
            'country' => ['required_without:address_id', 'string', new KnownCountryCode('delivery.country.invalid')],
            'city' => ['required_if:delivery_type,street_address', 'prohibited_if:delivery_type,pickup_point', 'string', 'max:255', new PlainText()],
            'address_line_1' => ['required_if:delivery_type,street_address', 'prohibited_if:delivery_type,pickup_point', 'string', 'max:255', new PlainText()],
            // COUR-2a.5: REQUIRED for a delivery to an address (four digits for Bulgaria, any non-empty value elsewhere). A pick-up point carries none:
            // its postcode comes from the settlement the point belongs to (the placement snapshot), never from the form.
            'postal_code' => ['required_if:delivery_type,street_address', 'nullable', 'prohibited_if:delivery_type,pickup_point', 'string', 'max:255', new PlainText(), new \App\Rules\DeliveryPostalCode()],
            'address_line_2' => ['nullable', 'prohibited_if:delivery_type,pickup_point', 'string', 'max:255', new PlainText()],
            // Delivery type is the only thing that may vary these three: they
            // keep their required_if/prohibited_if shape exactly. What is added
            // is a WIDTH and CONTENT guard — each is stored in a varchar(255)
            // column, so max:255 makes an overlong value a 422 field error
            // rather than a 500 from MySQL, and PlainText refuses a control
            // character or a bidirectional override.
            'carrier_code' => ['required_if:delivery_type,pickup_point', 'prohibited_if:delivery_type,street_address', 'string', 'max:255', new PlainText()],
            // A pick-up point is IDENTIFIED (a courier's reference, later) or DESCRIBED (the customer's own text in pickup_point_address,
            // below): the reference and the name are optional, the description is required (checkout form v2, section 3).
            'pickup_point_reference' => ['nullable', 'prohibited_if:delivery_type,street_address', 'string', 'max:255', new PlainText()],
            // The display snapshot of the chosen office (stage 4f): what the customer saw, required for a NEW pickup address and
            // refused for a street address. Text for people; the reference above is the identifier, and nothing verifies these.
            'pickup_point_name' => ['nullable', 'prohibited_if:delivery_type,street_address', 'string', 'max:255', new PlainText()],
            // COUR-2a: a point chosen from the courier's list carries OUR id and no text (the server writes the text); `pickup_point_manual` says
            // the page showed the free-text field instead (the courier is off, has no points, or a list failed to load): today's behaviour for it.
            'pickup_point_id' => ['nullable', 'prohibited_if:delivery_type,street_address', 'string', 'regex:/^\d{1,18}$/D'],
            'pickup_point_manual' => ['nullable', 'prohibited_if:delivery_type,street_address', 'boolean'],
            'pickup_point_address' => [\Illuminate\Validation\Rule::requiredIf(fn (): bool => request()->input('delivery_type') === 'pickup_point' && trim((string) request()->input('pickup_point_id', '')) === '' && ! $this->listApplies()), 'nullable', 'prohibited_if:delivery_type,street_address', 'string', 'max:255', new PlainText()],
            'settlement' => ['required_if:delivery_type,pickup_point', 'prohibited_if:delivery_type,street_address', 'string', 'max:255', new PlainText()],
            // The KIND of the pickup point (stage 5g-2a, design 9.3.6): office | locker, OPTIONAL in this stage (a pickup order with none is
            // priced as "kind unspecified", never cheaper than a stated kind). Today a CLAIM, read once through PickupKindSource.
            'pickup_point_kind' => ['nullable', 'prohibited_if:delivery_type,street_address', 'string', 'in:office,locker'],
            // The REGION (state / province) of a STREET address (checkout RN-1, checkout-region-and-note-design.md 2.4): free text. Whether it is
            // required, optional or ignored for the typed country is the merchant's rule (CheckoutRegionPolicy), applied by the orchestrator.
            'region' => ['nullable', 'prohibited_if:delivery_type,pickup_point', 'string', 'max:100', new PlainText()],
            // The customer's NOTE to the order (RN-1, design 3): up to 1000 characters, line breaks allowed, nothing else of a control kind.
            'customer_note' => ['nullable', 'string', 'max:1000', new PlainMultilineText()],
            // The shipping choice (stage 4e). Only the TYPE and size are checked here, so an array, an object or a huge
            // string never reaches the resolver; the shape rules (digits, `qh_` + 40) are the resolver's alone, and a
            // missing value is its `shipping_required`, not a validation error. Validation messages never echo input.
            'shipping_method_id' => ['nullable', 'string', 'max:64'],
            'quote_handle' => ['nullable', 'string', 'max:128'],
            'expected_shipping_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
        ];
    }

    private function orderToArray(Order $order): array
    {
        return [
            'id' => $order->id(),
            'email' => $order->email(),
            'subtotal' => $this->moneyToArray($order->subtotal()),
            'total' => $this->moneyToArray($order->total()),
            'discount_amount' => $this->moneyToArray($order->discount()),
            'status' => $order->status()->value,
            'applied_promotion_code' => $order->appliedPromotionCode(),
            'delivery_type' => $order->deliveryType()->value,
            'recipient_first_name' => $order->recipientFirstName(),
            'recipient_last_name' => $order->recipientLastName(),
            'phone' => $order->phone(),
            'country' => $order->country(),
            'city' => $order->city(),
            'postal_code' => $order->postalCode(),
            'address_line_1' => $order->addressLine1(),
            'address_line_2' => $order->addressLine2(),
            'carrier_code' => $order->carrierCode(),
            'pickup_point_reference' => $order->pickupPointReference(),
            'settlement' => $order->settlement(),
            'pickup_point_name' => $order->pickupPointName(),
            'pickup_point_address' => $order->pickupPointAddress(),
            'pickup_point_kind' => $order->pickupPointKind(),
            'region' => $order->region(),
            'customer_note' => $order->customerNote(),
            'lines' => $this->saleLinesToArray($order->transactionId()),
        ];
    }

    /**
     * The order's lines, straight from the sale-line SNAPSHOT this request has
     * just written — never re-derived from the cart (already claimed by this
     * checkout: the claim records the order id and leaves the cart's lines in
     * place — a known Cart defect, see sandbox-manual-test-checklist.md's
     * scenario 10) and never re-priced. Eight display fields per line: product
     * name, SKU, the sold attributes exactly as recorded, quantity, final and
     * regular unit price, this line's share of the promotion discount, and what
     * was actually paid for it.
     *
     * COST IS DELIBERATELY ABSENT — no unit cost, no profit, no margin of any kind.
     * SaleLine carries those operational facts (§3.13) and the admin surface reads
     * them, but this is the CUSTOMER-facing storefront API: a customer's browser
     * must never receive the shop's cost basis.
     * tests/Feature/CheckoutResponseOrderLinesTest.php asserts their absence.
     *
     * Read server-side by the transaction id the order already carries, so the
     * storefront never needs a second lookup to render a confirmation page.
     *
     * @return array<int, array<string, mixed>>
     */
    private function saleLinesToArray(string $transactionId): array
    {
        $transaction = $this->transactions->findByIdWithSaleLines($transactionId);

        if ($transaction === null) {
            // Structurally impossible in this request: the orchestrator wrote this
            // transaction moments ago. A missing one is real corruption, so this
            // fails loudly rather than returning an order with no lines.
            throw new LogicException(
                "CheckoutController: transaction \"{$transactionId}\" was not found immediately after checkout."
            );
        }

        return array_map(fn (SaleLine $line): array => [
            'product_name' => $line->productName(),
            'sku' => $line->sku(),
            'attributes' => $line->soldAttributes(),
            'quantity' => $line->quantity(),
            'final_unit_price' => $this->moneyToArrayOrNull($line->finalUnitPrice()),
            'regular_unit_price' => $this->moneyToArrayOrNull($line->regularUnitPrice()),
            'promotion_discount_share' => $this->moneyToArrayOrNull($line->promotionDiscountShare()),
            'net_paid_amount' => $this->moneyToArrayOrNull($line->netPaidAmount()),
        ], $transaction->saleLines());
    }

    private function paymentToArray(Payment $payment): array
    {
        return [
            'id' => $payment->id(),
            'method' => $payment->method(),
            'status' => $payment->status()->value,
            'amount' => $this->moneyToArray($payment->amount()),
        ];
    }

    /** Same {minor, currency} shape CartController::moneyToArray() already produces. */
    private function moneyToArray(Money $money): array
    {
        return ['minor' => $money->minorValue(), 'currency' => $money->currency()->code()];
    }

    /**
     * SaleLine's snapshot amounts are nullable (§3.13 Q2 — genuinely unknown, not
     * zero), so they pass through as null rather than being invented here.
     *
     * @return array{minor: int, currency: string}|null
     */
    private function moneyToArrayOrNull(?Money $money): ?array
    {
        return $money === null ? null : $this->moneyToArray($money);
    }

    /**
     * CI-fix: the moment an order is placed. Taken from the APP clock (`now()`), not `new DateTimeImmutable()`: in production the
     * two read the same system clock, but only `now()` follows a test's frozen or travelled time. With the real clock, a test that
     * froze the time at hh:mm:ss.000 stored the order at ss+1 whenever the checkout crossed into the next second, and every check
     * against the frozen clock (the one-hour full order page, the guest replay window) was a second off: RightsAndOrderPageTest::
     * test_the_hour_boundary_is_exact was flaky.
     *
     * Cut to a whole second because `orders.placed_at` is TIMESTAMP(0): Eloquent writes it as `Y-m-d H:i:s`, so the database never
     * holds the fraction. Cutting it here makes the order in memory (the checkout's answer, the replay check, every reader in this
     * request) hold exactly what the database holds, not a value up to a second later.
     */
    private static function placementTime(): \DateTimeImmutable
    {
        return now()->startOfSecond()->toDateTimeImmutable();
    }

    /** The suppression list (email or phone) holds this person; a list that cannot be read (no hash key) counts as «yes»: nobody is added by mistake. */
    private function isSuppressed(string $email, string $phone, ?string $country): bool
    {
        try {
            return app(\App\Privacy\SuppressionList::class)->isSuppressed($email, $phone, $country);
        } catch (\App\Privacy\PrivacyNotConfigured) {
            return true;
        }
    }
}
