<?php

namespace App\Services;

/**
 * Cross-domain usage facts PromotionValidator needs but never queries
 * itself — assembled by the caller (CartController today,
 * CheckoutOrchestrator later) from EasyCo\Order\Contracts\
 * OrderRepository::hasAnyForAccount() and EasyCo\Promotions\Contracts\
 * PromotionRedemptionRepository's count methods. PromotionValidator
 * itself never queries anything, per its own documented posture.
 *
 * A CALLER MAY LEGITIMATELY SKIP A QUERY IT KNOWS IS UNCONSUMED — e.g.
 * CartController::resolvePromotion() only calls hasAnyForAccount()/the
 * count methods when the Promotion actually has the corresponding
 * setting (newCustomersOnly()/usageLimitTotal()/usageLimitPerCustomer())
 * — so false/0 here can mean either "genuinely false/zero" or "not
 * queried because nothing would have read it." Never read a value out
 * of this DTO in isolation and assume it reflects a real query; only
 * PromotionValidator's own gated reads are guaranteed correct.
 */
final class PromotionUsageContext
{
    public function __construct(
        private readonly bool $customerHasPreviousOrders,
        private readonly int $redemptionsTotal,
        private readonly int $redemptionsForCustomer,
    ) {
    }

    /** SEC-4a: by the account OR the email OR the phone (PromotionCustomerHistory); false for a guest in the cart, who has no identity yet. */
    public function customerHasPreviousOrders(): bool
    {
        return $this->customerHasPreviousOrders;
    }

    /** Existing redemptions of this Promotion, across all customers. */
    public function redemptionsTotal(): int
    {
        return $this->redemptionsTotal;
    }

    /** SEC-4a: existing redemptions by THIS customer (the account OR the email OR the phone); 0 for a guest in the cart, who has no identity yet. */
    public function redemptionsForCustomer(): int
    {
        return $this->redemptionsForCustomer;
    }
}
