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
 *  - hasPreviousOrders(): a not-cancelled order that is the account's, or carries the email key or the phone key
 *    (hasPreviousOrdersForShare(): the same question as a locking read that leaves the order being placed out, for the locked re-check — VAL-1).
 *
 * Owner decision 2 (SEC-4a.1): a guest order placed with the email of a verified account that its owner has NOT added (its row in
 * `order_attach_requests` for that account is `pending`, or `dismissed`: «Не е моя») does not change THAT account's «new customer» status:
 * hasPreviousOrders() leaves it out when the customer is that account. It still counts for anyone else who names the same email or phone,
 * and for the per-customer limit.
 *
 * Every key is indexed (orders.email_key / phone_key, promotion_redemptions.promotion_id); an anonymous customer costs no query.
 *
 * VAL-1.1: the two LOCKING reads lock only THIS customer's rows. A locking read waits on every row it reads that another transaction
 * holds, so one that scans (an OR over three columns, or `id != ?`, made MySQL read the orders table by its primary key, and the
 * redemptions query read every redemption of the promotion) made a checkout wait for — and time out on — every OTHER customer's
 * uncommitted order. Each identity (the account, the email key, the phone key) is therefore its own lookup through its own index,
 * named (forceIndex) so a small or empty table cannot tip the optimizer back to a scan; the rest of the conditions filter the rows
 * found. At READ COMMITTED (config/database.php) there are no gap locks, so such a lookup locks only the matching rows. Pinned by
 * tests/Feature/Concurrency/CustomerLockScopeTest.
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

        if ($forShare) {
            return $this->countRedemptionsForShare($promotionId, $customer);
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
        return ! $customer->isAnonymous() && $this->previousOrders($customer, $exceptOrderId)->exists();
    }

    /**
     * hasPreviousOrders()'s LOCKING sibling (VAL-1, VAL-0 #1), for PromotionRedeemer's re-check of «new customers only» under the promotion's
     * row lock: a shared-lock read, so an order of the same customer committed by another checkout while this one waited on the lock is
     * seen, whatever the session's isolation level (the soft check ran long before, in an older snapshot). $orderId — the order being
     * placed or edited — is left out: it is never its own «previous order». The rows locked: THIS customer's orders, through their indexes.
     */
    public function hasPreviousOrdersForShare(PromotionCustomer $customer, string $orderId): bool
    {
        if ($customer->isAnonymous()) {
            return false;
        }

        // one indexed lookup per identity, UNION-ed; each part carries its own lock (MySQL does not extend a lock across a UNION)
        $lookups = array_map(
            fn (array $identity) => $this->previousOrders($customer, $orderId, $identity)->select('id')->sharedLock(),
            self::identities($customer, accountIndex: 'ord_account_id_foreign'),
        );
        $query = array_shift($lookups);

        foreach ($lookups as $lookup) {
            $query->union($lookup);
        }

        return $query->first() !== null;
    }

    /**
     * @param  ?array{0: string, 1: string, 2: string}  $identity  one identity [column, value, index] (the locking read), or null for
     *                                                             «any of the customer's identities» (the soft read)
     */
    private function previousOrders(PromotionCustomer $customer, ?string $exceptOrderId, ?array $identity = null): Builder
    {
        return DB::table('orders')
            ->when($identity !== null, fn (Builder $query) => $this->throughIndex($query, $identity[2])->where($identity[0], $identity[1]))
            ->where('status', '!=', OrderStatus::CANCELLED->value)
            ->when($exceptOrderId !== null, static fn (Builder $query) => $query->where('id', '!=', $exceptOrderId))
            ->when($identity === null, fn (Builder $query) => $query->where(function (Builder $query) use ($customer): void {
                if ($customer->accountId !== null) {
                    $query->orWhere('account_id', $customer->accountId);
                }

                $this->keysOf($query, $customer);
            }))
            ->when($customer->accountId !== null, static fn (Builder $query) => $query->whereNotIn('id', static fn (Builder $pending) => $pending
                ->select('order_id')
                ->from('order_attach_requests')
                ->where('account_id', $customer->accountId)
                ->whereIn('status', [GuestOrderAttacher::PENDING, GuestOrderAttacher::DISMISSED])));
    }

    /**
     * redemptionsForShare(): this promotion's unreleased redemptions that are the account's (through (promotion_id, account_id)), or
     * whose order carries the email key or the phone key (the customer's orders found and locked through their key indexes, then their
     * redemptions through promotion_redemptions.order_id). A redemption reached both ways is counted once, as the soft count does.
     */
    private function countRedemptionsForShare(string $promotionId, PromotionCustomer $customer): int
    {
        $redemptionIds = [];

        if ($customer->accountId !== null) {
            $byAccount = $this->throughIndex(DB::table('promotion_redemptions'), 'promo_redemptions_promotion_account_index')
                ->where('promotion_id', $promotionId)
                ->where('account_id', $customer->accountId)
                ->whereNull('released_at')
                ->sharedLock()
                ->pluck('id');

            foreach ($byAccount as $id) {
                $redemptionIds[(string) $id] = true;
            }
        }

        $keys = array_values(array_filter(self::identities($customer, accountIndex: 'ord_account_id_foreign'), static fn (array $identity): bool => $identity[0] !== 'account_id'));

        if ($keys !== []) {
            $lookups = array_map(fn (array $identity) => $this->throughIndex(DB::table('orders'), $identity[2])->select('id')->where($identity[0], $identity[1])->sharedLock(), $keys);
            $orders = array_shift($lookups);

            foreach ($lookups as $lookup) {
                $orders->union($lookup);
            }

            $orderIds = $orders->pluck('id')->all();

            if ($orderIds !== []) {
                $byOrder = $this->throughIndex(DB::table('promotion_redemptions'), 'promo_redemptions_order_id_foreign')
                    ->whereIn('order_id', $orderIds)
                    ->where('promotion_id', $promotionId)
                    ->whereNull('released_at')
                    ->sharedLock()
                    ->pluck('id');

                foreach ($byOrder as $id) {
                    $redemptionIds[(string) $id] = true;
                }
            }
        }

        return count($redemptionIds);
    }

    /**
     * The customer's identities, each [column, value, the index that finds it].
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function identities(PromotionCustomer $customer, string $accountIndex): array
    {
        return array_values(array_filter([
            $customer->accountId !== null ? ['account_id', $customer->accountId, $accountIndex] : null,
            $customer->emailKey !== null ? ['email_key', $customer->emailKey, 'ord_email_key_index'] : null,
            $customer->phoneKey !== null ? ['phone_key', $customer->phoneKey, 'ord_phone_key_index'] : null,
        ]));
    }

    /**
     * The index hint, on MySQL / MariaDB only: there it keeps a locking read a lookup however small the table (the FK indexes named here
     * are the ones InnoDB creates for the constraint — they do not exist on SQLite, which has no row locks to keep narrow).
     */
    private function throughIndex(Builder $query, string $index): Builder
    {
        return in_array($query->getConnection()->getDriverName(), ['mysql', 'mariadb'], true) ? $query->forceIndex($index) : $query;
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
