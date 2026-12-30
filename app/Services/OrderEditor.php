<?php

namespace App\Services;

use App\Enums\OrderEventType;
use App\Orders\OrderPayments;
use App\Orders\PaymentMethodRules;
use App\Rules\StaffText;
use App\Services\Exceptions\PromotionNoLongerValidException;
use App\Services\Exceptions\SaleLineOrderReconciliationException;
use App\Services\Exceptions\StaleOrderEditException;
use DateTimeImmutable;
use EasyCo\Extensibility\Hook;
use EasyCo\OperationalSales\SaleLine;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\Exceptions\OrderNotEditableException;
use EasyCo\Order\Order;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Contracts\PriceQuote;
use EasyCo\Pricing\Money;
use EasyCo\Promotions\Contracts\PromotionRedemptionRepository;
use EasyCo\Promotions\Contracts\PromotionRepository;
use EasyCo\Promotions\Contracts\PromotionScopeRepository;
use EasyCo\Promotions\Promotion;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * THE ONE PLACE AN ORDER IS EDITED BEFORE IT SHIPS — order-editing-design.md
 * §5 (the unit of work), §6 (money), §7 (promotions), §9 (events and hook).
 * One apply() call = one DB::transaction() = one edit revision.
 *
 * It follows OrderStatusChanger's own shape exactly: lock the order FIRST
 * (findByIdForUpdate), do every write from inside that one lock, write one
 * order_events row, and fire the hook only after the commit. ORDER_MANAGE
 * (who may open the dialog) is the admin action's job (stage 4). ORDER_DISCOUNT
 * is NOT only the panel's any more (SEC-4b, security review finding 9): a
 * manual line discount is refused inside OrderLineEditor, the one writer every
 * edit goes through, through StaffPermissionPolicy (fail-closed without an
 * acting staff member); and a RAISED quantity passes SellabilityPolicy
 * there too (SEC-2's one «can this be sold now» rule).
 *
 * THE STEPS, IN ORDER (each refusal happens before the first write that
 * could not be rolled back — and everything is inside one transaction, so
 * even a late refusal rolls the whole edit back together):
 *
 *   1  revision compare-and-set (StaleOrderEditException)      — nothing else runs on a stale form
 *   2  status gate (OrderNotEditableException)                 — placed/confirmed only
 *   3  money gate (OrderNotEditableException::becausePaymentSettled) — any settled payment refuses the whole edit
 *   4  resolve the order's CURRENT lines (§4.4)
 *   5  plan the promotion over the lines the edit will produce, and
 *      resolve each resulting line's promotionDiscountShare
 *   6  OrderLineEditor::apply() — the ledger, stock (or nothing, when no line changes)
 *   7  totals recomputed FROM the resulting lines -> Order::reviseTotals()/bumpEditRevision()
 *   8  redemption release / new redemption
 *   9  the payment: void-and-reissue a pending one for the new total
 *   10 one order_events(EDITED) row
 *
 * WHY THE PROMOTION IS PLANNED (5) BEFORE THE LINES ARE WRITTEN (6) — a
 * difference from the order the stage's brief lists them in: a SALE line's
 * promotionDiscountShare is fixed at construction and never rewritable
 * (operational-sales-domain-design.md §3.2/§3.13), and OrderLineEditor writes
 * lines with the shares it is handed. The shares depend on the resulting
 * line set (a fixed-amount code re-allocates across every applicable line; a
 * percentage over a changed base changes each changed line's share), so they
 * must be computed from the PROSPECTIVE resulting lines and passed in; there
 * is no way to write the lines first and fix the shares afterwards. The
 * prospective lines are derived from the very same change entries the editor
 * then writes, and the totals are then recomputed from what it actually wrote
 * (and reconciled against the promotion's own discount) so the two cannot
 * drift silently.
 *
 * A LINE WHOSE SHARE CHANGES IS REPLACED, NOT PATCHED: an untouched line
 * whose new share differs from its own is fully reversed and re-written by
 * the editor's existing "discount" change (its own §7 redistribution hook)
 * carrying its own unchanged discretionary discount. That is the ledger's
 * honest answer to an immutable line — never an in-place rewrite.
 *
 * TOTALS, THE SAME FORMULA CheckoutOrchestrator USES, EXTENDED FOR THE ONE
 * THING CHECKOUT NEVER HAS — a manual (discretionary) discount:
 * subtotal = sum of each line's amount (unit price x quantity, before any
 * discount); discount = sum of each line's promotionDiscountShare PLUS its
 * discretionaryDiscount; the GOODS total = subtotal - discount = sum of
 * netPaidAmount. The ORDER's total is that plus the order's stored shipping
 * (shipping-domain-design.md §7): an edit never re-prices shipping, so
 * Order::reviseTotals() adds the shipping it already holds, and the
 * pending-payment comparison and reissue use that resulting total. The
 * ledger reconciliation stays goods-only — shipping is not a SaleLine.
 * For a checkout order discretionary is zero on every line, so the goods
 * formula collapses exactly to CheckoutOrchestrator's own
 * `subtotal - promotionDiscount`, and CheckoutOrchestrator::
 * assertSaleLinesReconcileWithOrder()'s two sums (shares == discount,
 * netPaid == goods total) hold by construction here too.
 */
final class OrderEditor
{
    private const CHANGE_ADD = 'add';

    private const CHANGE_REMOVE = 'remove';

    private const CHANGE_QUANTITY = 'change_quantity';

    private const CHANGE_DISCOUNT = 'discount';

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly PaymentRepository $payments,
        private readonly OrderCurrentLinesResolver $currentLinesResolver,
        private readonly OrderLineEditor $lineEditor,
        private readonly OrderEventRecorder $events,
        private readonly PendingPaymentReissuer $paymentReissuer,
        private readonly PromotionRepository $promotions,
        private readonly PromotionScopeRepository $promotionScopes,
        private readonly PromotionRedemptionRepository $promotionRedemptions,
        private readonly PromotionRedeemer $promotionRedeemer,
        private readonly PromotionValidator $promotionValidator,
        private readonly PromotionDiscountCalculator $promotionDiscountCalculator,
        private readonly PromotionUsageContextAssembler $usageContextAssembler,
        private readonly CatalogScopeResolver $scopeResolver,
        private readonly PaymentReceiptReader $paymentReceipts,
        private readonly \App\Shipments\OrderEditGuard $voucherGuard,
        private readonly OrderAddLinePricer $addLinePricer,
        private readonly PaymentMethodRules $methodRules,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $lineChanges  OrderLineEditor::apply()'s own $changes shape, passed through — except that every promotionDiscountShare is OWNED BY THIS CLASS: the share on an "add" change's pricedLine, and on a "discount" change, is overwritten with the one this edit's promotion plan resolves. An empty list is a promotion-only edit. The delivery is changed by App\Services\DeliveryChange\OrderDeliveryChanger alone.
     *
     * @throws InvalidArgumentException Empty/unknown order id; a malformed or contradictory change; a legacy line with no §3.13 snapshot; an anomalous payment state.
     * @throws StaleOrderEditException If $expectedRevision is no longer the order's edit_revision.
     * @throws OrderNotEditableException If the status is not placed/confirmed, or a payment has already settled.
     * @throws \App\Services\Exceptions\OrderEditBlockedByVoucherException If the order has a live voucher (COUR-3a.6).
     * @throws \App\Services\Exceptions\PaymentReceiptUnreconciledException If a bank transfer was received for the order and not reconciled.
     * @throws PromotionNoLongerValidException If a code that is kept or newly set is not valid for the resulting lines — never silently dropped; the merchant removes it explicitly. VAL-1 / VAL-1.1 (owner decisions): a KEPT code is not re-checked for being active, its dates or its usage limits, and when the edit takes the order below its minimum spend or above its maximum spend its discount is removed (not refused) — keptCodeRemovedByEdit() lets the dialog say so first.
     * @throws \EasyCo\Inventory\Exceptions\InsufficientStockException If an added/increased unit cannot be reserved.
     */
    public function apply(
        string $orderId,
        int $expectedRevision,
        array $lineChanges,
        OrderPromotionCodeChange $promotionCode,
        ?string $editedBy,
        ?string $editedByName,
        ?string $reason,
        DateTimeImmutable $occurredAt,
    ): void {
        if (trim($orderId) === '') {
            throw new InvalidArgumentException('OrderEditor: orderId must not be empty.');
        }

        $order = DB::transaction(fn (): Order => $this->applyWithinTransaction(
            $orderId,
            $expectedRevision,
            $lineChanges,
            $promotionCode,
            $editedBy,
            $editedByName,
            $reason,
            $occurredAt,
        ));

        // AFTER the commit, and only because the edit really happened
        // (§9, order-lifecycle-design.md §11 item 9): a refused or rolled-
        // back edit never reaches this line.
        Hook::fire('order.edited', $order, $order->editRevision());
    }

    /**
     * SEC-5e (F-006): every "add" change keeps only the variation id, the quantity and the manual discount the caller sent; the price,
     * the cost, the product name and the sku are the live ones, resolved through OrderAddLinePricer (sellable-now rule included: a
     * variation that cannot be sold, or has no price in the order's currency, refuses the whole edit with that class's own exception,
     * before any write). The manual discount stays the caller's — OrderLineEditor guards it with ORDER_DISCOUNT and the line's own
     * total; the promotion share is overwritten by the promotion plan afterwards. An entry that is not shaped like an add (no usable
     * variation id or quantity) is left as it is, so OrderLineEditor refuses it with its usual message.
     *
     * @param  array<int, array<string, mixed>>  $lineChanges
     * @return array<int, array<string, mixed>>
     */
    private function resolveAddedLines(array $lineChanges, \EasyCo\Pricing\Currency $currency): array
    {
        foreach ($lineChanges as $position => $change) {
            if (! is_array($change) || ($change['change'] ?? null) !== self::CHANGE_ADD || ! is_array($change['pricedLine'] ?? null)) {
                continue;
            }

            $sent = $change['pricedLine'];
            $variationId = $sent['variationId'] ?? null;
            $quantity = $sent['quantity'] ?? null;

            if (! is_string($variationId) || trim($variationId) === '' || ! is_int($quantity) || $quantity < 1) {
                continue;
            }

            $resolved = $this->addLinePricer->pricedChange($variationId, $quantity, $currency);

            if (array_key_exists('discretionaryDiscount', $sent)) {
                $resolved['pricedLine']['discretionaryDiscount'] = $sent['discretionaryDiscount'];
            }

            $lineChanges[$position] = $resolved;
        }

        return $lineChanges;
    }

    private function applyWithinTransaction(
        string $orderId,
        int $expectedRevision,
        array $lineChanges,
        OrderPromotionCodeChange $promotionCode,
        ?string $editedBy,
        ?string $editedByName,
        ?string $reason,
        DateTimeImmutable $occurredAt,
    ): Order {
        StaffText::reason($reason); // VAL-4b

        $order = $this->orders->findByIdForUpdate($orderId);

        if ($order === null) {
            throw new InvalidArgumentException("OrderEditor: order \"{$orderId}\" does not exist.");
        }

        // 0. ACC-4b: an anonymised order is never edited again (acc-4-gdpr-design.md D8). First of all: its refusal is the stable reason
        // `order_anonymised`, whatever the revision or the status says.
        if ($order->isAnonymised()) {
            throw OrderNotEditableException::becauseAnonymised($order->status());
        }

        // 1. The stale-form check comes before every other guard (§5 step 3).
        if ($order->editRevision() !== $expectedRevision) {
            throw new StaleOrderEditException($orderId, $expectedRevision, $order->editRevision());
        }

        // 2. An explicit, early status gate. reviseTotals()/reviseDelivery()
        // would refuse the same fact later, but only AFTER lines and stock
        // had been written (all rolled back, but wasted) and — more
        // importantly — the refusal for a shipped order that also has a
        // settled payment would then depend on which guard happened to run
        // first. Kept so the refusal order is stated, not incidental.
        if (! in_array($order->status(), [OrderStatus::PLACED, OrderStatus::CONFIRMED], true)) {
            throw OrderNotEditableException::because($order->status());
        }

        // 2b. COUR-3a.6: a live voucher at a courier blocks every edit (App\Shipments\OrderEditGuard, courier-integration-design.md §15.16). After the status
        // gate on purpose: a shipped order is still refused by the status first, and the «cancel the voucher to edit» advice is given only where it would help.
        $this->voucherGuard->assertAllowed($orderId, $order->status());

        // 3. E3's money gate: one settled payment refuses the WHOLE edit.
        $orderPayments = $this->payments->findByOrderId($orderId);

        // 3a. PAY-2: an online payment (or one of an unknown method) is never edited, settled or not: an edit would charge again.
        $named = OrderPayments::named($orderPayments);

        if ($named !== null && $this->methodRules->settledByProviderOnly($named->method())) {
            throw OrderNotEditableException::becauseOnlinePayment($order->status());
        }

        foreach ($orderPayments as $payment) {
            if ($payment->isSettled()) {
                throw OrderNotEditableException::becausePaymentSettled($order->status());
            }
        }

        // 3b. A bank transfer received and not reconciled (refunds R4a-2): the edit would void and reissue
        // the pending payment under money already in hand. Refused by name.
        $this->paymentReceipts->assertReconciled($orderPayments);

        $pendingPayment = $this->paymentReissuer->currentPending($orderPayments, $orderId);

        // 4. The order's current lines.
        $currentLines = $this->currentLinesResolver->resolve($order);

        // 4b. SEC-5e (F-006): an added line is resolved HERE, from the variation and the quantity alone — whatever price, cost, name
        // or sku the caller carried is replaced by the live ones (OrderAddLinePricer, the one rule the storefront checkout prices by).
        $lineChanges = $this->resolveAddedLines($lineChanges, $order->currency());

        // 5. The promotion plan, and every resulting line's share.
        $plan = $this->planPromotion($order, $currentLines, $lineChanges, $promotionCode);

        // 6. The ledger and stock — skipped only when the edit changes no
        // line at all (a delivery-only edit, or a kept code with nothing to
        // recompute), where there is nothing to write and no Transaction to
        // point the event at.
        $editTransactionId = null;
        $resultingLines = $currentLines;

        if ($plan['changes'] !== []) {
            $result = $this->lineEditor->apply(
                currentLines: $currentLines,
                changes: $plan['changes'],
                clientId: $order->clientId(),
                occurredAt: $occurredAt,
                editedBy: $editedBy,
                editedByName: $editedByName,
                reason: $reason,
            );

            $editTransactionId = $result->transaction()->id();
            $resultingLines = $result->resultingLines();
        }

        // 7. Totals from what was actually written.
        [$subtotal, $discount, $goodsTotal, $shareSum] = $this->totalsFrom($order, $resultingLines);

        if ($plan['promotionDiscount'] !== null && ! $shareSum->equals($plan['promotionDiscount'])) {
            throw new SaleLineOrderReconciliationException(
                "Sum of resulting SaleLine promotionDiscountShare ({$shareSum->minorValue()}) does not equal ".
                "the promotion's own discount ({$plan['promotionDiscount']->minorValue()})."
            );
        }

        // The ORDER's total is the goods total plus the stored shipping, which
        // reviseTotals() adds itself; $goodsTotal (sum of netPaid) stays the
        // ledger's number and was already reconciled inside totalsFrom().
        $order->reviseTotals($subtotal, $discount, $plan['appliedCode']);
        $total = $order->total();

        // Only after reviseTotals() has succeeded (bumpEditRevision()'s own
        // documented ordering contract).
        $order->bumpEditRevision();

        $this->orders->save($order);

        // 8. Promotion redemption bookkeeping.
        if ($plan['releaseRedemption']) {
            $redemption = $this->promotionRedemptions->findByOrderId($orderId);

            if ($redemption !== null && ! $redemption->isReleased()) {
                $redemption->release($occurredAt);
                $this->promotionRedemptions->save($redemption);
            }
        }

        if ($plan['redeem'] !== null) {
            $this->promotionRedeemer->redeemAtomically($plan['redeem'], $orderId, PromotionCustomer::of($order->accountId(), $order->email(), $order->phone(), $order->country()), $occurredAt);
        }

        // 9. THE MONEY CONSEQUENCE (§6). Compared against the pending
        // payment's OWN amount — which equals the order's previous total
        // whenever the two agree, as every writer here keeps them — so a
        // same-total edit touches no payment and a payment that had somehow
        // drifted from the order is corrected rather than left stale.
        if ($pendingPayment !== null && ! $pendingPayment->amount()->equals($total)) {
            if ($total->isPositive()) {
                $this->paymentReissuer->reissueFor($pendingPayment, $total, $occurredAt);
            } else {
                $this->paymentReissuer->voidOnly($pendingPayment, $occurredAt);
            }
        }

        // 10. One event, both statuses null (an edit is not a transition).
        $this->events->record(
            orderId: $orderId,
            type: OrderEventType::EDITED,
            fromStatus: null,
            toStatus: null,
            reason: $reason,
            transactionId: $editTransactionId,
            occurredAt: $occurredAt,
        );

        return $order;
    }

    /**
     * Resolves the promotion state and, with it, every resulting line's
     * share; returns the change entries to hand OrderLineEditor (with every
     * share this class owns written into them) and the promotion facts the
     * later steps need. See the class docblock for why this precedes the
     * write.
     *
     * @param  array<int, SaleLine>  $currentLines
     * @param  array<int, array<string, mixed>>  $lineChanges
     * @return array{changes: array<int, array<string, mixed>>, appliedCode: ?string, promotionDiscount: ?Money, releaseRedemption: bool, redeem: ?Promotion, removedKeptCode?: ?array{code: string, limit: 'minimum'|'maximum', amount: Money}}
     */
    private function planPromotion(Order $order, array $currentLines, array $lineChanges, OrderPromotionCodeChange $codeChange): array
    {
        $applied = $order->appliedPromotionCode();
        $newPromotion = null;

        if ($codeChange->isSet()) {
            $newPromotion = $this->promotions->findByCode($codeChange->code())
                ?? throw new PromotionNoLongerValidException($codeChange->code(), 'not_found');

            // "Set" to the code the order already carries is not a new use of
            // it: treated as unchanged, so it neither releases nor
            // re-redeems. Compared against the RESOLVED promotion's own code
            // (codes are stored normalised), never the raw string typed.
            if ($applied !== null && $newPromotion->code() === $applied) {
                $codeChange = OrderPromotionCodeChange::unchanged();
                $newPromotion = null;
            }
        }

        // A kept code over lines this edit does not touch: nothing about
        // the lines changed, so neither can the discount — and re-validating
        // would only let the passage of time (an expiry since placement)
        // block an unrelated delivery edit. Every line already carries its
        // own share; nothing is recomputed and nothing is written here.
        if ($codeChange->isUnchanged() && $lineChanges === []) {
            return ['changes' => [], 'appliedCode' => $applied, 'promotionDiscount' => null, 'releaseRedemption' => false, 'redeem' => null, 'removedKeptCode' => null];
        }

        $prospective = $this->prospectiveLines($currentLines, $lineChanges);
        $zero = Money::zero($order->currency());

        $promotion = null;
        $usage = null;
        $release = false;
        $redeem = null;
        $kept = false;

        if ($codeChange->isRemoved()) {
            $release = $applied !== null;
        } elseif ($codeChange->isSet()) {
            $promotion = $newPromotion;
            $release = $applied !== null;
            $redeem = $promotion;
            // This order itself must not count as the customer's "previous
            // order" for a new-customers-only code.
            // SEC-4a: the customer is the order's account OR its email OR its phone.
            $usage = $this->usageContextAssembler->assemble($promotion, PromotionCustomer::of($order->accountId(), $order->email(), $order->phone(), $order->country()), $order->id());
        } elseif ($applied !== null) {
            $promotion = $this->promotions->findByCode($applied)
                ?? throw new PromotionNoLongerValidException($applied, 'not_found');
            // The code was already validly redeemed by THIS order at
            // placement, so its usage limits and new-customers rule were
            // checked then and this order's own redemption is what a
            // recount would now see: a neutral context answers "is it still
            // valid for these lines" without the order counting against
            // itself. VAL-1 / VAL-1.1 (owner decisions): neither are its
            // DATES nor whether it is still ACTIVE (keptOnOrder below) — it
            // was valid when the order was placed.
            $usage = new PromotionUsageContext(false, 0, 0);
            $kept = true;
        }

        $removedKeptCode = null;
        $shares = array_fill(0, count($prospective), $zero);
        $promotionDiscount = $zero;

        if ($promotion !== null) {
            $scopes = $this->promotionScopes->findByPromotionId($promotion->id());

            $validatorLines = array_map(static fn (array $line): array => [
                'variationId' => $line['variationId'],
                'quantity' => $line['quantity'],
                'unitPrice' => $line['unitPrice'],
                'lineTotal' => $line['lineTotal'],
                'productId' => $line['productId'],
                'matchingScopeReferenceIds' => $line['matchingScopeReferenceIds'],
                'isDiscounted' => $line['isDiscounted'],
            ], $prospective);

            $subtotal = $zero;
            foreach ($validatorLines as $line) {
                $subtotal = $subtotal->add($line['lineTotal']);
            }

            $validation = $this->promotionValidator->validate($promotion, $scopes, $subtotal, $order->accountId(), $validatorLines, $usage, keptOnOrder: $kept);
            $spendLimit = match ($validation->isValid() ? null : $validation->reason()) {
                'minimum_spend_not_met' => ['minimum', $promotion->minimumSpend()],
                'maximum_spend_exceeded' => ['maximum', $promotion->maximumSpend()],
                default => null,
            };

            if ($kept && $spendLimit !== null) {
                // VAL-1 / VAL-1.1 (owner decisions): the spend limits ARE still checked for a kept code; an edit that takes the order
                // below its minimum or above its maximum removes the discount (the code leaves the order, its redemption is released)
                // — the edit dialog says so before the merchant saves (keptCodeRemovedByEdit()).
                $removedKeptCode = ['code' => $promotion->code(), 'limit' => $spendLimit[0], 'amount' => $spendLimit[1]];
                $release = true;
                $promotion = null;
            } elseif (! $validation->isValid()) {
                // Refused, never dropped: the merchant asked for (or kept)
                // this code and must remove it explicitly to proceed.
                throw new PromotionNoLongerValidException($promotion->code(), $validation->reason());
            }
        }

        if ($promotion !== null) {
            $applicableIds = array_flip($validation->applicableVariationIds());
            $applicableLines = array_filter(
                $validatorLines,
                static fn (array $line): bool => isset($applicableIds[$line['variationId']])
            );

            $discountResult = $this->promotionDiscountCalculator->calculate($promotion, array_values($applicableLines));
            $sharesByIndex = array_combine(array_keys($applicableLines), $discountResult->perLineShares());

            foreach (array_keys($validatorLines) as $index) {
                $shares[$index] = $sharesByIndex[$index] ?? $zero;
            }

            $promotionDiscount = $discountResult->amount();
        }

        return [
            'changes' => $this->withShares($lineChanges, $currentLines, $prospective, $shares),
            'appliedCode' => $promotion?->code(),
            'promotionDiscount' => $promotionDiscount,
            'releaseRedemption' => $release,
            'redeem' => $redeem,
            'removedKeptCode' => $removedKeptCode,
        ];
    }

    /**
     * VAL-1 / VAL-1.1 (owner decisions): would this edit REMOVE the code the order already carries, because the order falls below its
     * minimum spend or goes over its maximum spend? The edit dialog's one plain line before saving ('limit' says which, 'amount' is it). Read-only — no lock, no write; the same plan apply() makes. Null when the
     * code stays (or the edit is refused for another reason, which apply() reports itself).
     *
     * @param  array<int, array<string, mixed>>  $lineChanges  as apply() takes them
     * @return ?array{code: string, limit: 'minimum'|'maximum', amount: Money}
     */
    public function keptCodeRemovedByEdit(string $orderId, array $lineChanges, OrderPromotionCodeChange $promotionCode): ?array
    {
        $order = $this->orders->findById($orderId);

        if ($order === null || $order->appliedPromotionCode() === null || ! $promotionCode->isUnchanged() || $lineChanges === []) {
            return null;
        }

        try {
            return $this->planPromotion($order, $this->currentLinesResolver->resolve($order), $lineChanges, $promotionCode)['removedKeptCode'];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The lines the edit WILL produce, in the order OrderLineEditor's own
     * resultingLines() returns them (a replaced line keeps its position,
     * added lines follow in the order named), with the per-line facts
     * PromotionValidator needs. Scope facts come from one batched
     * CatalogScopeResolver::forVariations() call. isDiscounted is read off
     * the line's OWN price snapshot by PriceQuote::isOnSale() (final below
     * regular, VAL-1) — the only honest source for a line already sold, and
     * the same definition the live quote's isDiscounted() uses at checkout.
     *
     * A malformed change entry is refused HERE, with a plain
     * InvalidArgumentException, because this method has to read the entries
     * before OrderLineEditor ever sees them; the editor stays the
     * authoritative validator of everything else.
     *
     * @param  array<int, SaleLine>  $currentLines
     * @param  array<int, array<string, mixed>>  $lineChanges
     * @return array<int, array{originId: ?string, variationId: string, quantity: int, unitPrice: Money, lineTotal: Money, productId: ?string, matchingScopeReferenceIds: array<string, string[]>, isDiscounted: bool}>
     */
    private function prospectiveLines(array $currentLines, array $lineChanges): array
    {
        $byId = [];
        foreach ($currentLines as $line) {
            $byId[(string) $line->id()] = $line;
        }

        $removed = [];
        $quantities = [];
        $adds = [];

        foreach ($lineChanges as $index => $change) {
            if (! is_array($change) || ! isset($change['change']) || ! in_array($change['change'], [self::CHANGE_ADD, self::CHANGE_REMOVE, self::CHANGE_QUANTITY, self::CHANGE_DISCOUNT], true)) {
                throw new InvalidArgumentException("OrderEditor: lineChanges[{$index}] is not a change entry with a known \"change\" kind.");
            }

            if ($change['change'] === self::CHANGE_ADD) {
                $priced = $change['pricedLine'] ?? null;

                if (! is_array($priced) || ! is_string($priced['variationId'] ?? null) || ! is_int($priced['quantity'] ?? null)
                    || ! ($priced['finalUnitPrice'] ?? null) instanceof Money || ! ($priced['regularUnitPrice'] ?? null) instanceof Money) {
                    throw new InvalidArgumentException("OrderEditor: lineChanges[{$index}] is an \"add\" without a usable pricedLine.");
                }

                $adds[] = $priced;

                continue;
            }

            $origin = $change['originatingLine'] ?? null;

            if (! $origin instanceof SaleLine || ! isset($byId[(string) $origin->id()])) {
                throw new InvalidArgumentException("OrderEditor: lineChanges[{$index}] names a line that is not one of the order's current lines.");
            }

            $originId = (string) $origin->id();

            if ($change['change'] === self::CHANGE_REMOVE) {
                $removed[$originId] = true;
            } elseif ($change['change'] === self::CHANGE_QUANTITY) {
                if (! is_int($change['quantity'] ?? null) || $change['quantity'] < 1) {
                    throw new InvalidArgumentException("OrderEditor: lineChanges[{$index}] needs an integer quantity of at least 1.");
                }

                $quantities[$originId] = $change['quantity'];
            }
        }

        $entries = [];

        foreach ($currentLines as $line) {
            $id = (string) $line->id();

            if (isset($removed[$id])) {
                continue;
            }

            $entries[] = [
                'originId' => $id,
                'variationId' => (string) $line->priceableId(),
                'quantity' => $quantities[$id] ?? $line->quantity(),
                'unitPrice' => $line->finalUnitPrice(),
                'isDiscounted' => PriceQuote::isOnSale($line->regularUnitPrice(), $line->finalUnitPrice()),
            ];
        }

        foreach ($adds as $priced) {
            $entries[] = [
                'originId' => null,
                'variationId' => $priced['variationId'],
                'quantity' => $priced['quantity'],
                'unitPrice' => $priced['finalUnitPrice'],
                'isDiscounted' => PriceQuote::isOnSale($priced['regularUnitPrice'], $priced['finalUnitPrice']),
            ];
        }

        $scopes = $this->scopeResolver->forVariations(array_values(array_unique(array_map(
            static fn (array $entry): string => $entry['variationId'],
            $entries,
        ))));

        return array_map(static function (array $entry) use ($scopes): array {
            $scope = $scopes[$entry['variationId']] ?? ['productId' => null, 'matchingScopeReferenceIds' => []];

            return $entry + [
                'lineTotal' => $entry['unitPrice']->multiply($entry['quantity']),
                'productId' => $scope['productId'],
                'matchingScopeReferenceIds' => $scope['matchingScopeReferenceIds'],
            ];
        }, $entries);
    }

    /**
     * Writes every resolved share into the change list handed to
     * OrderLineEditor: onto each "add"'s pricedLine, onto each existing
     * "discount" entry, as a companion "discount" entry for a line whose
     * quantity changes (the editor merges it with the quantity change into
     * ONE reversal + ONE replacement), and as a fresh "discount" entry for an
     * otherwise-untouched line whose share moved. A companion/fresh entry
     * carries the line's OWN discretionary discount unchanged. A line whose
     * share is already right and that no change names is left alone — no
     * churn in the ledger.
     *
     * @param  array<int, array<string, mixed>>  $lineChanges
     * @param  array<int, SaleLine>  $currentLines
     * @param  array<int, array<string, mixed>>  $prospective  prospectiveLines()'s result, in resulting-line order.
     * @param  array<int, Money>  $shares  Same indexing as $prospective.
     * @return array<int, array<string, mixed>>
     */
    private function withShares(array $lineChanges, array $currentLines, array $prospective, array $shares): array
    {
        $changes = array_values($lineChanges);
        $shareByOrigin = [];
        $addShares = [];

        foreach ($prospective as $index => $entry) {
            if ($entry['originId'] === null) {
                $addShares[] = $shares[$index];
            } else {
                $shareByOrigin[$entry['originId']] = $shares[$index];
            }
        }

        $addPosition = 0;
        $hasDiscountEntry = [];

        foreach ($changes as $position => $change) {
            if ($change['change'] === self::CHANGE_ADD) {
                $changes[$position]['pricedLine']['promotionDiscountShare'] = $addShares[$addPosition++];

                continue;
            }

            if ($change['change'] === self::CHANGE_DISCOUNT) {
                $originId = (string) $change['originatingLine']->id();
                $hasDiscountEntry[$originId] = true;
                $changes[$position]['promotionDiscountShare'] = $shareByOrigin[$originId] ?? $change['originatingLine']->promotionDiscountShare();
            }
        }

        // Every surviving line no "discount" entry already covers: a
        // quantity-changed line gets a companion entry so its replacement
        // carries the new share, and an untouched line whose share moved is
        // replaced too; a line whose share is already right is left alone.
        foreach ($currentLines as $line) {
            $originId = (string) $line->id();

            if (isset($hasDiscountEntry[$originId]) || ! isset($shareByOrigin[$originId])) {
                continue;
            }

            $share = $shareByOrigin[$originId];

            if ($share->equals($line->promotionDiscountShare())) {
                continue;
            }

            $changes[] = [
                'change' => self::CHANGE_DISCOUNT,
                'originatingLine' => $line,
                'discretionaryDiscount' => $line->discretionaryDiscount(),
                'promotionDiscountShare' => $share,
            ];
        }

        return $changes;
    }

    /**
     * @param  array<int, SaleLine>  $lines  The lines totals are summed over.
     * @return array{0: Money, 1: Money, 2: Money, 3: Money} [subtotal, discount, GOODS total (sum of netPaid, no shipping), promotion-share sum]
     */
    private function totalsFrom(Order $order, array $lines): array
    {
        $zero = Money::zero($order->currency());
        $subtotal = $zero;
        $shareSum = $zero;
        $discretionarySum = $zero;
        $total = $zero;

        foreach ($lines as $line) {
            $share = $line->promotionDiscountShare();
            $discretionary = $line->discretionaryDiscount();
            $net = $line->netPaidAmount();

            if ($share === null || $discretionary === null || $net === null) {
                throw new InvalidArgumentException("OrderEditor: a resulting line of order \"{$order->id()}\" carries no §3.13 snapshot.");
            }

            $subtotal = $subtotal->add($line->amount());
            $shareSum = $shareSum->add($share);
            $discretionarySum = $discretionarySum->add($discretionary);
            $total = $total->add($net);
        }

        $discount = $shareSum->add($discretionarySum);

        if (! $subtotal->subtract($discount)->equals($total)) {
            throw new SaleLineOrderReconciliationException(
                "Recomputed subtotal ({$subtotal->minorValue()}) minus discount ({$discount->minorValue()}) does not equal ".
                "the sum of the lines' netPaidAmount ({$total->minorValue()})."
            );
        }

        return [$subtotal, $discount, $total, $shareSum];
    }
}
