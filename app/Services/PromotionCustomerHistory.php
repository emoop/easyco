<?php

namespace App\Services;

use EasyCo\Order\Enums\OrderStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * SEC-4a (owner decision 1): the two per-customer facts of a promotion, for a customer identified by the account OR the email key OR the
 * phone key (PromotionCustomer). App layer on purpose: it joins the Promotions table to the Order table, which neither package may do
 * (CLAUDE.md rule 9). Read by PromotionUsageContextAssembler (the soft checks of the cart, checkout and the order editor) and by
 * PromotionRedeemer (the locked check inside the transaction): ONE definition of «the same customer».
 *
 *  - redemptions(): this promotion's unreleased redemptions that are the account's, or whose order carries the email key or the phone key
 *    (redemptionsForShare(): the same count as a locking read, for the locked re-check — SEC-5b).
 *  - hasPreviousOrders(): a not-cancelled order that is the account's, or carries the email key or the phone key.
 *
 * Owner decision 2 (SEC-4a.1): a guest order placed with the email of a verified account that its owner has NOT added (its row in
 * `order_attach_requests` for that account is `pending`, or `dismissed`: «Не е моя») does not change THAT account's «new customer» status:
 * hasPreviousOrders() leaves it out when the customer is that account. It still counts for anyone else who names the same email or phone,
 * and for the per-customer limit.
 *
 * Every key is indexed (orders.email_key / phone_key, promotion_redemptions.promotion_id); an anonymous customer costs no query.
 */
final class PromotionCustomerHistory
{
    public function redemptions(string $promotionId, PromotionCustomer $customer): int
    {
        return $this->countRedemptions($promotionId, $customer, false);
    }

    /**
     * redemptions()'s LOCKING sibling (SEC-5b), for PromotionRedeemer's re-check under the promotion's row lock: the redemptions AND
     * the orders that carry the email / phone key are read with a shared row lock (MySQL does not extend an outer locking clause into
     * a subquery, so the subquery has its own). A locking read always sees the latest committed rows, so a redemption — and its new
     * order — committed by another checkout while this one waited on the lock is counted, whatever the session's isolation level.
     * The rows locked: this promotion's redemptions and THIS customer's orders, found through their indexes.
     */
    public function redemptionsForShare(string $promotionId, PromotionCustomer $customer): int
    {
        return $this->countRedemptions($promotionId, $customer, true);
    }

    private function countRedemptions(string $promotionId, PromotionCustomer $customer, bool $forShare): int
    {
        if ($customer->isAnonymous()) {
            return 0;
        }

        return DB::table('promotion_redemptions')
            ->where('promotion_id', $promotionId)
            ->whereNull('released_at')
            ->where(function (Builder $query) use ($customer, $forShare): void {
                if ($customer->accountId !== null) {
                    $query->orWhere('account_id', $customer->accountId);
                }

                if ($customer->emailKey !== null || $customer->phoneKey !== null) {
                    $query->orWhereIn('order_id', function (Builder $orders) use ($customer, $forShare): void {
                        $this->ordersOf($orders, $customer);
                        $forShare && $orders->sharedLock();
                    });
                }
            })
            ->when($forShare, static fn (Builder $query) => $query->sharedLock())
            ->count();
    }

    public function hasPreviousOrders(PromotionCustomer $customer, ?string $exceptOrderId = null): bool
    {
        if ($customer->isAnonymous()) {
            return false;
        }

        return DB::table('orders')
            ->where('status', '!=', OrderStatus::CANCELLED->value)
            ->when($exceptOrderId !== null, static fn (Builder $query) => $query->where('id', '!=', $exceptOrderId))
            ->where(function (Builder $query) use ($customer): void {
                if ($customer->accountId !== null) {
                    $query->orWhere('account_id', $customer->accountId);
                }

                $this->keysOf($query, $customer);
            })
            ->when($customer->accountId !== null, static fn (Builder $query) => $query->whereNotIn('id', static fn (Builder $pending) => $pending
                ->select('order_id')
                ->from('order_attach_requests')
                ->where('account_id', $customer->accountId)
                ->whereIn('status', [GuestOrderAttacher::PENDING, GuestOrderAttacher::DISMISSED])))
            ->exists();
    }

    private function ordersOf(Builder $orders, PromotionCustomer $customer): void
    {
        $orders->select('id')->from('orders')->where(fn (Builder $query) => $this->keysOf($query, $customer));
    }

    private function keysOf(Builder $query, PromotionCustomer $customer): void
    {
        if ($customer->emailKey !== null) {
            $query->orWhere('email_key', $customer->emailKey);
        }

        if ($customer->phoneKey !== null) {
            $query->orWhere('phone_key', $customer->phoneKey);
        }
    }
}
