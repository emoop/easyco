<?php

namespace App\Services;

use App\Services\Exceptions\PromotionNoLongerValidException;
use DateTimeImmutable;
use EasyCo\Promotions\Contracts\PromotionRedemptionRepository;
use EasyCo\Promotions\Promotion;
use EasyCo\Promotions\PromotionRedemption;
use Illuminate\Support\Facades\DB;

/**
 * The authoritative usage-limit enforcement, per checkout-domain-design.md
 * §7: locks the Promotion row, re-counts existing redemptions against both
 * limits, and only inserts if both still hold — a weaker guarantee than a
 * true DB constraint (depends on every caller using this inside its own
 * transaction), stated plainly, matching §7's own posture.
 *
 * EXTRACTED VERBATIM FROM CheckoutOrchestrator (stage 3b) so that placement
 * and an order EDIT that applies a new code share ONE implementation of the
 * locked re-check rather than two copies that could drift — the same reason
 * PromotionUsageContextAssembler exists. Behaviour, exception and lock are
 * unchanged for checkout.
 *
 * ASSUMES IT IS ALREADY INSIDE AN OPEN TRANSACTION: the row lock is only
 * meaningful there, and this class opens none of its own.
 */
final class PromotionRedeemer
{
    public function __construct(
        private readonly PromotionRedemptionRepository $promotionRedemptions,
        private readonly PromotionCustomerHistory $history,
    ) {}

    /**
     * SEC-4a (owner decision 1): the per-customer count is the customer's — the account OR the email OR the phone (PromotionCustomerHistory,
     * the same definition as the soft check) — so a GUEST is limited too. The redemption row still records only the account (null for a guest):
     * its order carries the email and the phone.
     *
     * @throws PromotionNoLongerValidException With reason `new_customers_only`, `usage_limit_reached` or `usage_limit_per_customer_reached`.
     */
    public function redeemAtomically(
        Promotion $promotion,
        string $orderId,
        PromotionCustomer $customer,
        DateTimeImmutable $redeemedAt,
    ): void {
        DB::table('promotions')->where('id', $promotion->id())->lockForUpdate()->first();

        // SEC-5b: the two counts that decide are LOCKING reads. The calling transaction has made plain reads long before this lock
        // (the checkout's cart and soft promotion check, the editor's plan): under REPEATABLE READ a plain count here would read
        // THAT old snapshot and miss a redemption another checkout committed while this one waited on the lock — a single-use
        // code taken twice. The sessions run at READ COMMITTED (config/database.php), where a plain count would see it too; the
        // locking reads make this check hold on its own, whatever the session's level.
        // VAL-1 (VAL-0 #1): «new customers only» decided again, under the lock, by a LOCKING read: two first orders of the same new
        // customer placed at once both passed the soft check; the second must see the first. The order being placed is left out.
        if ($promotion->newCustomersOnly() && $this->history->hasPreviousOrdersForShare($customer, $orderId)) {
            throw new PromotionNoLongerValidException($promotion->code(), 'new_customers_only');
        }

        if ($promotion->usageLimitTotal() !== null) {
            $count = $this->promotionRedemptions->countForPromotionForShare($promotion->id());

            if ($count >= $promotion->usageLimitTotal()) {
                throw new PromotionNoLongerValidException($promotion->code(), 'usage_limit_reached');
            }
        }

        if ($promotion->usageLimitPerCustomer() !== null) {
            $countForCustomer = $this->history->redemptionsForShare((string) $promotion->id(), $customer);

            if ($countForCustomer >= $promotion->usageLimitPerCustomer()) {
                throw new PromotionNoLongerValidException($promotion->code(), 'usage_limit_per_customer_reached');
            }
        }

        $redemption = new PromotionRedemption(
            id: null,
            promotionId: $promotion->id(),
            orderId: $orderId,
            accountId: $customer->accountId,
            redeemedAt: $redeemedAt,
        );

        $this->promotionRedemptions->save($redemption);
    }
}
