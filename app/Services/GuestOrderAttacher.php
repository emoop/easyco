<?php

namespace App\Services;

use App\Mail\AccountMails;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Extensibility\Hook;
use EasyCo\Order\IdentityKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ACC-2: guest orders are attached to an account BY EMAIL. Every order with `account_id IS NULL` whose email key (`orders.email_key`: the customer's email
 * trimmed and lower-cased, written by the order repository, indexed `ord_email_key_index`) equals the account's own email gets `account_id` = this account. An order of another
 * account is never moved (the update is conditional on `account_id IS NULL`, so even a race cannot move it). Only a VERIFIED, not deleted account attaches anything: the
 * mailbox must be proven first.
 *
 * Triggers: the first verification of the email (verify link, or the password reset that verifies an unverified email), a confirmed email change (the NEW address),
 * and the `accounts:attach-guest-orders` command. In chunks of CHUNK ids; idempotent (a second run finds nothing).
 *
 * SEC-4a (owner decision 2): a guest PLACEMENT with the email of a verified account no longer attaches anything. The order stays a guest order, one row in
 * `order_attach_requests` records that the owner was asked, and the owner gets ONE mail («Направена е поръчка с вашия имейл. Ваша ли е?») with a signed link
 * valid REQUEST_TTL_DAYS days; confirm() attaches it only for that account, once, before the link expires (OrderClaimController: logged in to THAT account).
 * attach() never takes an order that has such a row: an order someone placed with the owner's email after the mailbox was proven is the owner's only when
 * the owner says so. An unverified account gets no mail and no row (as before: nothing).
 *
 * attach() NEVER throws (a trigger must not turn into a 500): a failure is logged with the account id and the count so far only (no email), and the next trigger
 * or the command retries. The hook `account.orders_attached` `(string $accountId, int $count)` is fired once, after the writes, only when something was attached.
 */
final class GuestOrderAttacher
{
    public const CHUNK = 200;

    /** SEC-4a: how long the «is this order yours?» link stays valid */
    public const REQUEST_TTL_DAYS = 7;

    /** SEC-4a: the SignedLink purpose of that link */
    public const CLAIM_PURPOSE = 'order-claim';

    public function __construct(
        private readonly AccountMails $mails,
    ) {
    }

    public function attach(AccountModel $account): int
    {
        $count = 0;

        try {
            if ($account->email_verified_at === null || $account->trashed()) {
                return 0;
            }

            $key = IdentityKeys::email($account->email);

            if ($key === null) {
                return 0;
            }

            do {
                $ids = DB::table('orders')->whereNull('account_id')->where('email_key', $key)
                    // SEC-4a: an order its placement asked the owner about is attached only by confirm()
                    ->whereNotExists(static fn ($q) => $q->select(DB::raw(1))->from('order_attach_requests')->whereColumn('order_attach_requests.order_id', 'orders.id'))
                    ->orderBy('id')->limit(self::CHUNK)->pluck('id');
                $moved = $ids->isEmpty() ? 0 : DB::table('orders')->whereIn('id', $ids)->whereNull('account_id')->update(['account_id' => $account->getKey()]);
                $count += $moved;
            } while ($ids->count() === self::CHUNK && $moved > 0);
        } catch (Throwable $e) {
            Log::warning('account.orders_attach_failed', ['account_id' => $account->getKey(), 'attached_so_far' => $count, 'exception' => $e::class]);
        }

        if ($count > 0) {
            try {
                Hook::fire('account.orders_attached', (string) $account->getKey(), $count);
            } catch (Throwable $e) {
                Log::warning('account.orders_attached_hook_failed', ['account_id' => $account->getKey(), 'exception' => $e::class]);
            }
        }

        return $count;
    }

    /**
     * SEC-4a: a guest placement. When a VERIFIED, not deleted account owns the order's email, record the request (one per order) and mail the owner the
     * signed link; nothing is attached. Never throws (the checkout must not fail, nor answer differently, because an account exists). Returns whether
     * the owner was asked.
     */
    public function afterGuestPlacement(string $orderId, string $email): bool
    {
        try {
            $account = AccountModel::query()->where('email', mb_strtolower(trim($email)))->whereNotNull('email_verified_at')->first();

            if ($account === null || $account->trashed()) {
                return false;
            }

            $expiresAt = now()->addDays(self::REQUEST_TTL_DAYS)->startOfSecond();
            $requestId = DB::table('order_attach_requests')->insertGetId([
                'order_id' => $orderId,
                'account_id' => $account->getKey(),
                'expires_at' => $expiresAt,
                'confirmed_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('account.order_claim_request_failed', ['order_id' => $orderId, 'exception' => $e::class]);

            return false;
        }

        $this->mails->orderClaim($account->email, (string) $requestId, $orderId, $expiresAt->getTimestamp(), self::REQUEST_TTL_DAYS);

        return true;
    }

    /**
     * SEC-4a: the owner confirmed. Attaches the order of request $requestId to $account only when the request is THAT account's, still open and not
     * expired, and the order is still a guest order. ONE conditional update each (two confirmations at once attach once). Returns false for anything
     * else, which the page shows as the one neutral «invalid link» answer.
     */
    public function confirm(string $requestId, AccountModel $account): bool
    {
        $attached = DB::transaction(function () use ($requestId, $account): bool {
            $request = DB::table('order_attach_requests')->where('id', $requestId)->lockForUpdate()->first();

            if (! $this->isOpenFor($request, $account)) {
                return false;
            }

            DB::table('order_attach_requests')->where('id', $requestId)->whereNull('confirmed_at')->update(['confirmed_at' => now(), 'updated_at' => now()]);

            return DB::table('orders')->where('id', $request->order_id)->whereNull('account_id')->update(['account_id' => $account->getKey()]) === 1;
        });

        if ($attached) {
            try {
                Hook::fire('account.orders_attached', (string) $account->getKey(), 1);
            } catch (Throwable $e) {
                Log::warning('account.orders_attached_hook_failed', ['account_id' => $account->getKey(), 'exception' => $e::class]);
            }
        }

        return $attached;
    }

    /** SEC-4a: the request may still be confirmed by $account (its own, open, not expired, the order still a guest order). The page's GET asks this too. */
    public function isOpenFor(?object $request, AccountModel $account): bool
    {
        return $request !== null
            && (string) $request->account_id === (string) $account->getKey()
            && $request->confirmed_at === null
            && now()->lessThanOrEqualTo($request->expires_at)
            && DB::table('orders')->where('id', $request->order_id)->whereNull('account_id')->exists();
    }
}
