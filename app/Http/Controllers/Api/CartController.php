<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Rules\PlainText;
use App\Rules\ValidQuantity;
use App\Services\CartFreeShippingHint;
use App\Services\CartPricing;
use App\Services\CartPricingResult;
use App\Services\CatalogScopeResolver;
use App\Settings\StoreLocale;
use App\Services\PublicPromotionList;
use App\Services\Quantities;
use App\Services\SellabilityMode;
use App\Services\SellabilityPolicy;
use App\Services\StockAdjuster;
use App\Services\UnpricedLines;
use App\Services\VariationDisplayReader;
use App\Storefront\Cart\CartLineEnricher;
use DateTimeImmutable;
use EasyCo\Cart\Cart;
use EasyCo\Cart\CartLine;
use EasyCo\Cart\CartLineAdder;
use EasyCo\Cart\Contracts\CartRepository;
use EasyCo\Cart\Exceptions\InsufficientStockForCartException;
use EasyCo\Catalog\Contracts\VariationRepository;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\Persistence\Eloquent\StockLevelModel;
use EasyCo\Pricing\Contracts\PriceContext;
use EasyCo\Pricing\Contracts\PriceResolver;
use EasyCo\Pricing\DefaultCurrency;
use EasyCo\Pricing\Exceptions\PriceNotConfiguredException;
use EasyCo\Pricing\Money;
use EasyCo\Promotions\Contracts\PromotionRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;

/**
 * The Cart HTTP surface — see cart-domain-design.md §4/§10 for the
 * identification rules (account vs. session-token) and §4 for why
 * PriceContext assembly (Catalog-reading) lives here rather than
 * inside the Cart package itself.
 *
 * PRICE-NOT-CONFIGURED HANDLING, in two different places, on purpose
 * (never a broad RuntimeException catch in either — that would also
 * swallow EloquentPriceResolver's OTHER, genuinely
 * system-misconfiguration throw site, which must keep failing loudly)
 * — see cart-domain-design.md §12:
 * - store() catches EasyCo\Pricing\Exceptions\PriceNotConfiguredException
 *   around the line being actively added and returns a clean 422 —
 *   you cannot add an unpriced variation to a cart.
 * - serializeCart() catches it per line, individually, for lines
 *   ALREADY in the cart whose price has since been fully removed — a
 *   single unpriced line degrades gracefully (unit_price/line_total
 *   null, price_available: false, excluded from the cart total)
 *   rather than taking down the entire GET /api/cart response, or the
 *   response body of any write.
 *
 * SEC-2 — ONLY WHAT IS ON SALE (SellabilityPolicy in CART mode, the one rule every selling
 * path uses): store() and update() refuse a variation that cannot be bought now with
 * ONE fixed 422 answer, the same for an id that does not exist at all, so the public
 * route cannot be used to tell which (sequential) ids exist or are unreleased; a line
 * already in the cart that stopped being sellable is shown exactly like a line whose
 * price was removed (`price_available: false`, unit_price/line_total null, which the
 * storefront renders as «This item is no longer available») and is never counted as
 * payable. No new response key: the line shape is locked (CartLineEnricherTest).
 */
class CartController extends Controller
{
    public function __construct(
        private readonly CartRepository $carts,
        private readonly CartLineAdder $cartLineAdder,
        private readonly VariationRepository $variations,
        private readonly StockLevelRepository $stockLevels,
        private readonly PriceResolver $priceResolver,
        private readonly CatalogScopeResolver $catalogScopeResolver,
        private readonly PromotionRepository $promotions,
        private readonly CartPricing $cartPricing,
        private readonly VariationDisplayReader $displayReader,
        private readonly CartFreeShippingHint $freeShippingHint,
        private readonly CartLineEnricher $lineEnricher,
        private readonly PublicPromotionList $publicPromotions,
        private readonly StoreLocale $storeLocale,
        private readonly SellabilityPolicy $sellability,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        // P5: ONLY the cart read, and only when the cart page asks for it (?public_promotions=1), carries the list of public codes: the writes, checkout and the header badge never do.
        return response()->json($this->serializeCart($this->findCurrentCart($request), withPublicPromotions: $request->boolean('public_promotions')));
    }

    public function store(Request $request): JsonResponse
    {
        // SEC-2: no `exists:` rule — on a public route it answered «no such id» differently from «not on sale», which
        // revealed which sequential ids exist. An unknown id and an unsellable one now get the SAME answer below.
        $validated = $request->validate([
            'variation_id' => 'required|integer|min:1',
            'quantity' => $this->quantityRules(),
        ]);

        $variationId = (string) $validated['variation_id'];
        $quantity = $this->quantityOf($validated);
        $variation = $this->sellability->allows($variationId, SellabilityMode::CART) ? $this->variations->findById($variationId) : null;

        if ($variation === null) {
            return $this->notPurchasable();
        }

        $cart = $this->currentOrNewCart($request);
        $this->touchExpiry($cart);

        $currency = DefaultCurrency::get();
        $scope = $this->catalogScopeResolver->forVariation($variationId);

        try {
            $quote = $this->priceResolver->resolve(new PriceContext(
                priceableId: $variation->priceableId(),
                quantity: $quantity,
                currency: $currency->code(),
                productId: $scope['productId'],
                matchingScopeReferenceIds: $scope['matchingScopeReferenceIds'],
            ));
        } catch (PriceNotConfiguredException) {
            return response()->json([
                'message' => "Variation \"{$variationId}\" has no price configured yet and cannot be added to a cart.",
            ], 422);
        }

        $unitPrice = $quote->final->gross();

        try {
            // DRIBNI-3: one line never goes above the storefront's own limit (99) nor above the stock: the same number the product page's counter shows
            $this->cartLineAdder->addLine(
                $cart,
                $variationId,
                $quantity,
                $unitPrice->minorValue(),
                $unitPrice->currency()->code(),
                Quantities::CART_LINE_MAX,
            );
        } catch (InsufficientStockForCartException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'variation_id' => $e->variationId,
                'requested' => $e->requested,
                'available' => $e->available,
            ], 422);
        }

        return response()->json($this->serializeCart($cart), 201);
    }

    public function update(Request $request, string $variationId): JsonResponse
    {
        $quantity = $this->quantityOf($request->validate(['quantity' => $this->quantityRules()]));

        $cart = $this->findCurrentCart($request);

        if ($cart === null || ! $this->cartHasLine($cart, $variationId)) {
            return response()->json([
                'message' => "Variation \"{$variationId}\" is not in this cart.",
            ], 404);
        }

        // SEC-2: a line whose product was archived or made draft since it was added (or whose variation was hidden, VAL-4a.2) cannot be changed either (only removed).
        if (! $this->sellability->allows($variationId, SellabilityMode::CART)) {
            return $this->notPurchasable();
        }

        // DRIBNI-3: the same cap as the add: the stock or the storefront limit (99), whichever is smaller
        $available = min(Quantities::CART_LINE_MAX, $this->stockLevels->findByVariationId($variationId)->quantity());

        if ($quantity > $available) {
            return response()->json([
                'message' => "Cannot set quantity to {$quantity}: only {$available} available.",
                'variation_id' => $variationId,
                'requested' => $quantity,
                'available' => $available,
            ], 422);
        }

        $cart->updateLineQuantity($variationId, $quantity);
        $this->touchExpiry($cart);
        $this->carts->save($cart);

        return response()->json($this->serializeCart($cart));
    }

    public function destroy(Request $request, string $variationId): JsonResponse
    {
        $cart = $this->findCurrentCart($request);

        if ($cart === null || ! $this->cartHasLine($cart, $variationId)) {
            return response()->json([
                'message' => "Variation \"{$variationId}\" is not in this cart.",
            ], 404);
        }

        $cart->removeLine($variationId);
        $this->touchExpiry($cart);
        $this->carts->save($cart);

        return response()->json(null, 204);
    }

    /**
     * Applies a promo code to the current cart — does NOT compute or
     * reflect any discount amount; that's a separate, later prompt.
     * This only confirms the code corresponds to a real Promotion and
     * stores it on the Cart. Validity (is it still active, does the
     * scope match, etc.) is always recomputed live by serializeCart(),
     * never cached here.
     */
    public function applyPromotion(Request $request): JsonResponse
    {
        // max:255 is carts.applied_promotion_code's own width, and
        // promotions.code's: without it a 256-character code reached the column
        // and came back as a 500 instead of a field error. PlainText refuses a
        // control or bidirectional-formatting character; anything else (a quote,
        // a `<`, Cyrillic) is a legitimate code and is stored as typed.
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255', new PlainText()],
        ]);

        $cart = $this->findCurrentCart($request);

        if ($cart === null) {
            return response()->json(['message' => 'No cart to apply a promotion to.'], 404);
        }

        // SEC-4a (owner decision 3): a code that does not exist and one that exists but cannot be used by THIS cart now (inactive, not yet
        // active, expired, a limit reached, an account scope, the spend, no matching line…) get ONE answer: the same status and the same body,
        // no reason, and nothing is stored (the code already applied, if any, stays). The reason goes to the log for the merchant only.
        $promotion = $this->promotions->findByCode($validated['code']);
        $reason = $promotion === null ? 'not_found' : $this->refusalOf($cart, $validated['code']);

        if ($reason !== null) {
            Log::info('promotion.code_refused', ['promotion_id' => $promotion?->id(), 'reason' => $reason, 'cart_id' => (string) $cart->id()]);

            return response()->json(['message' => trans('api.promotion_code_invalid', [], $this->storeLocale->current())], 422);
        }

        $cart->applyPromotionCode($validated['code']);
        $this->touchExpiry($cart);
        $this->carts->save($cart);

        return response()->json($this->serializeCart($cart));
    }

    /**
     * SEC-4a: why $code cannot be used by $cart right now (PromotionValidator's reason code), or null when it can. The SAME shared calculation the
     * cart preview and checkout use (CartPricing), run on the cart with the code applied in memory only: nothing is saved here. A guest has no
     * email or phone yet, so the per-customer rules only count the account here; checkout counts the email and the phone too.
     */
    private function refusalOf(Cart $cart, string $code): ?string
    {
        $cart->applyPromotionCode($code);
        $accountId = Auth::guard('customer')->check() ? (string) Auth::guard('customer')->id() : null;

        return $this->cartPricing->price($cart, $accountId, DefaultCurrency::get()->code(), UnpricedLines::SKIP, includeUnitCost: false)->promotionRefusal();
    }

    /**
     * Clears whatever promo code is currently applied — always safe,
     * even if nothing was applied, same no-op-safe posture
     * Cart::clearPromotionCode() itself already has.
     */
    public function removePromotion(Request $request): JsonResponse
    {
        $cart = $this->findCurrentCart($request);

        if ($cart === null) {
            return response()->json(['message' => 'No cart to remove a promotion from.'], 404);
        }

        $cart->clearPromotionCode();
        $this->touchExpiry($cart);
        $this->carts->save($cart);

        return response()->json($this->serializeCart($cart));
    }

    /**
     * VAL-4a: the request's quantity, read by the ONE factory (whole digits only). The boundary refuses only what is not a quantity at all, up to what a stock column can hold: a
     * number above the line cap or above the stock keeps its own answer below (`requested` / `available`).
     *
     * @return list<mixed>
     */
    private function quantityRules(): array
    {
        return ['required', new ValidQuantity(StockAdjuster::MAX_QUANTITY)];
    }

    /** @param  array<string, mixed>  $validated */
    private function quantityOf(array $validated): int
    {
        return Quantities::parse($validated['quantity'], StockAdjuster::MAX_QUANTITY)->value();
    }

    /** SEC-2: the ONE answer for an unknown variation and one that is not on sale — fixed text, no id echoed; SEC-3: in the store's locale. */
    private function notPurchasable(): JsonResponse
    {
        return response()->json(['message' => trans('api.item_not_available', [], $this->storeLocale->current())], 422);
    }

    private function cartHasLine(Cart $cart, string $variationId): bool
    {
        foreach ($cart->lines() as $line) {
            if ($line->variationId() === $variationId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Read-only cart resolution — never creates a cart or a session
     * token. See cart-domain-design.md §10: a guest's cart token is
     * only ever generated on a WRITE, never a read.
     */
    private function findCurrentCart(Request $request): ?Cart
    {
        if (Auth::guard('customer')->check()) {
            return $this->carts->findByAccountId((string) Auth::guard('customer')->id());
        }

        // SEC-3: a request without a session (no frontend Origin/Referer) has no guest cart: an empty cart, never a 500.
        // The writes never get here without one (the `session.required` middleware answers them first).
        $token = $request->hasSession() ? $request->session()->get('cart_token') : null;

        return $token !== null ? $this->carts->findBySessionToken($token) : null;
    }

    /**
     * Write-path cart resolution — creates an (unsaved) Cart and, for
     * a guest with no session token yet, a fresh server-generated
     * token stored in the session, if neither already exists.
     * Deliberately never accepts a client-supplied token from the
     * request itself (cart-domain-design.md §10) — that would let
     * anyone read anyone else's cart by guessing one.
     */
    private function currentOrNewCart(Request $request): Cart
    {
        if (Auth::guard('customer')->check()) {
            $accountId = (string) Auth::guard('customer')->id();

            return $this->carts->findByAccountId($accountId) ?? Cart::forAccount($accountId, $this->expiry(true));
        }

        $token = $request->session()->get('cart_token');

        if ($token === null) {
            $token = (string) Str::uuid();
            $request->session()->put('cart_token', $token);
        }

        return $this->carts->findBySessionToken($token) ?? Cart::forGuest($token, $this->expiry(false));
    }

    private function expiryFor(Cart $cart): DateTimeImmutable
    {
        return $this->expiry($cart->accountId() !== null);
    }

    /** A write slides the expiry forward only when that gains at least this many seconds. */
    private const EXPIRY_SLIDE_MIN_SECONDS = 60;

    /**
     * The sliding expiry of the cart (every write pushes it out again), moved only when it GAINS at least a minute. The new expiry is "now + N days" at one-second
     * resolution, so without this a write one second after the previous one changed the stored value and rewrote the `carts` row (an extra UPDATE) while a write in
     * the same second did not: the cost of a write depended on the wall-clock second. A cart that is written to every few seconds keeps its row untouched and its
     * life is at most a minute shorter than "10 / 30 days after the last write", which no rule of cart-domain-design.md §9 can tell apart.
     */
    private function touchExpiry(Cart $cart): void
    {
        $new = $this->expiryFor($cart);

        if ($new->getTimestamp() - $cart->expiresAt()->getTimestamp() >= self::EXPIRY_SLIDE_MIN_SECONDS) {
            $cart->refreshExpiry($new);
        }
    }
    /** 30 days for account carts, 10 for guest carts — cart-domain-design.md §9. */
    private function expiry(bool $isAccountCart): DateTimeImmutable
    {
        return new DateTimeImmutable($isAccountCart ? '+30 days' : '+10 days');
    }

    private function serializeCart(?Cart $cart, bool $withPublicPromotions = false): array
    {
        $currency = DefaultCurrency::get();
        $subtotal = Money::fromMinorUnits(0, $currency);

        if ($cart === null) {
            return [
                'cart_id' => null,
                'lines' => [],
                'subtotal' => $this->moneyToArray($subtotal),
                'total' => $this->moneyToArray($subtotal),
                'promotion' => null,
                // No cart: no zone, no methods, nothing to say about free shipping.
                'free_shipping_hint' => null,
            ];
        }

        $lines = [];

        // ONE BATCHED DISPLAY READ FOR THE WHOLE CART — each line's product name,
        // SKU and attribute labels come from a single call, never one per line.
        // See VariationDisplayReader's own docblock for the four/five queries this
        // costs regardless of cart size, and
        // tests/Feature/CartLineDisplayFieldsTest.php for the measured numbers.
        $displayByVariationId = $this->displayReader->lineDisplayFor(array_map(
            static fn (CartLine $line): string => $line->variationId(),
            $cart->lines(),
        ));

        // S3b: each line's storefront product url and image, ONE batched call for the whole cart (CartLineEnricher),
        // merged by variation id below. Additive display fields; nothing about pricing or identity depends on them.
        $storefrontByVariationId = $this->lineEnricher->enrich(array_map(
            static fn (CartLine $line): string => $line->variationId(),
            $cart->lines(),
        ));

        // P5: each line's `max_quantity` (the most the quantity control may be set to) from ONE grouped stock read for the whole cart: the stock capped at the storefront's own limit, the same number the add and the update
        // enforce; a variation with no stock row has 0 (as StockLevelRepository::findByVariationId() says). Never one read per line.
        $stockByVariationId = [];

        foreach (StockLevelModel::query()->whereIn('variation_id', array_map(static fn (CartLine $line): string => $line->variationId(), $cart->lines()))->get(['variation_id', 'quantity']) as $level) {
            $stockByVariationId[(string) $level->variation_id] = (int) $level->quantity;
        }

        // The subtotal, the promotion and the discount come from the ONE shared
        // calculation checkout also uses (CartPricing, stage 3.0c). The preview's two
        // decisions are explicit: an unpriced line is SKIPPED and flagged (never
        // counted as 0, which would understate what the customer owes —
        // cart-domain-design.md §12), and an invalid promotion is REPORTED, not thrown.
        $accountId = Auth::guard('customer')->check() ? (string) Auth::guard('customer')->id() : null;
        $pricing = $this->cartPricing->price($cart, $accountId, $currency->code(), UnpricedLines::SKIP, includeUnitCost: false);
        $subtotal = $pricing->subtotal();

        foreach ($cart->lines() as $index => $line) {
            $priceAtAdd = $line->priceAtAddMinor() !== null
                ? $this->moneyToArray(Money::fromMinorUnits($line->priceAtAddMinor(), $line->priceAtAddCurrency()))
                : null;

            $priced = $pricing->lineResults()[$index];

            if ($priced === null) {
                $lines[] = [
                    'variation_id' => $line->variationId(),
                    'quantity' => $line->quantity(),
                    'price_at_add' => $priceAtAdd,
                    'unit_price' => null,
                    'line_total' => null,
                    'price_changed_since_add' => false,
                    'price_available' => false,
                    'product_name' => $displayByVariationId[$line->variationId()]['product_name'],
                    'sku' => $displayByVariationId[$line->variationId()]['sku'],
                    'attributes' => $displayByVariationId[$line->variationId()]['attributes'],
                    'product_url' => $storefrontByVariationId[$line->variationId()]['product_url'] ?? null,
                    'image' => $storefrontByVariationId[$line->variationId()]['image'] ?? null,
                    'max_quantity' => max(0, min(Quantities::CART_LINE_MAX, $stockByVariationId[$line->variationId()] ?? 0)),
                ];

                continue;
            }

            $unitPrice = $priced->unitPrice();
            $lineTotal = $priced->amount();

            $priceChanged = $line->priceAtAddMinor() !== null && (
                $line->priceAtAddMinor() !== $unitPrice->minorValue()
                || $line->priceAtAddCurrency() !== $unitPrice->currency()->code()
            );

            $lines[] = [
                'variation_id' => $line->variationId(),
                'quantity' => $line->quantity(),
                'price_at_add' => $priceAtAdd,
                'unit_price' => $this->moneyToArray($unitPrice),
                'line_total' => $this->moneyToArray($lineTotal),
                'price_changed_since_add' => $priceChanged,
                'price_available' => true,
                'product_name' => $displayByVariationId[$line->variationId()]['product_name'],
                'sku' => $displayByVariationId[$line->variationId()]['sku'],
                'attributes' => $displayByVariationId[$line->variationId()]['attributes'],
                'product_url' => $storefrontByVariationId[$line->variationId()]['product_url'] ?? null,
                'image' => $storefrontByVariationId[$line->variationId()]['image'] ?? null,
                'max_quantity' => max(0, min(Quantities::CART_LINE_MAX, $stockByVariationId[$line->variationId()] ?? 0)),
            ];
        }

        $promotion = $this->promotionToArray($pricing);

        $total = $pricing->goodsAfterDiscount();

        if ($total->isNegative()) {
            // Structurally impossible given FIXED_AMOUNT capping at
            // the eligible base (PromotionDiscountCalculator) — a
            // real bug to surface loudly, not silently clamp away.
            throw new LogicException(
                'Cart total went negative after applying a Promotion discount — this should never happen.'
            );
        }

        // The free-shipping hint (shipping stage 3e, §5.1): the SAME goods-after-
        // discount figure the totals above use (never recomputed), matched against
        // the store country's broad zone and its active methods — a FIXED few
        // reads, never one per cart line, and null whenever nothing applies.
        $freeShippingHint = $this->freeShippingHint->forCart($cart, $pricing->goodsAfterDiscount()->minorValue(), $currency->code());

        $response = [
            // The live cart's id, so a client can name the cart it is buying at
            // checkout — REQUIRED there since cart-domain-design.md §14.2, and the
            // only way a replay can be answered after the cart stops being current.
            'cart_id' => (string) $cart->id(),
            'lines' => $lines,
            'subtotal' => $this->moneyToArray($subtotal),
            'total' => $this->moneyToArray($total),
            'promotion' => $promotion,
            'free_shipping_hint' => $freeShippingHint?->toArray(),
        ];

        if ($withPublicPromotions) {
            // Left out entirely when there is nothing to list, so a shop with no public codes answers exactly as before.
            $publicPromotions = $this->publicPromotions->forCart($pricing, $accountId);

            if ($publicPromotions !== []) {
                // The texts travel with the list (localized here): the page's own text attributes are not touched, so the cacheable pages stay byte-identical.
                $response['public_promotions'] = ['texts' => trans('storefront.public_promos', [], $this->storeLocale->current()), 'items' => $publicPromotions];
            }
        }

        return $response;
    }

    /**
     * The `promotion` block of the cart response, from the shared pricing result.
     * Live-revalidated on every call and NEVER persisted (this runs on every GET):
     * an invalid applied code stays stored on the Cart and is only REPORTED here;
     * an explicit DELETE /api/cart/promotion is what removes it — the same
     * graceful-degradation posture as a line whose price was fully removed
     * (cart-domain-design.md §12).
     */
    private function promotionToArray(CartPricingResult $pricing): ?array
    {
        $code = $pricing->appliedPromotionCode();

        if ($code === null) {
            return null;
        }

        if ($pricing->promotionRefusal() !== null) {
            return $this->invalidPromotionResponse($code, $pricing->promotionRefusal());
        }

        $discountResult = $pricing->discountResult();

        return [
            'code' => $code,
            'valid' => true,
            'reason' => null,
            'applicable_variation_ids' => $pricing->applicableVariationIds(),
            'discount_amount' => $this->moneyToArray($discountResult->amount()),
            'discount_capped' => $discountResult->discountCapped(),
            'nominal_discount_amount' => $discountResult->nominalAmount() !== null
                ? $this->moneyToArray($discountResult->nominalAmount())
                : null,
        ];
    }

    private function invalidPromotionResponse(string $code, ?string $reason): array
    {
        return [
            'code' => $code,
            'valid' => false,
            'reason' => $reason,
            'applicable_variation_ids' => [],
            'discount_amount' => null,
            'discount_capped' => false,
            'nominal_discount_amount' => null,
        ];
    }

    private function moneyToArray(Money $money): array
    {
        return ['minor' => $money->minorValue(), 'currency' => $money->currency()->code()];
    }
}
