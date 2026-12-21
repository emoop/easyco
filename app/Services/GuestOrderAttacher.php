<?php

namespace App\Services;

use App\Enums\OrderEventType;
use DateTimeImmutable;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Extensibility\Hook;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\IdentityKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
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
 * SEC-4a.1 (owner decision 2, reworked): a guest PLACEMENT with the email of a verified account attaches nothing and sends no mail. It writes one `pending`
 * row in `order_attach_requests`; the owner, logged in, sees the order in a band on /account and /account/orders (pendingFor()) and either adds it to the
 * account (add(): once, only while it is still a guest order whose email key is the account's) or says «Не е моя» (dismiss(): hidden for good, the order stays
 * a guest order). attach() never takes an order that has such a row, whatever its status. An unverified account gets no row (as before: nothing).
 *
 * VAL-4d: the owner is written through the Order aggregate (see claimInOpenTransaction()), never by a raw update of `orders`.
 *
 * attach() NEVER throws (a trigger must not turn into a 500): a failure is logged with the account id and the count so far only (no email), and the next trigger
 * or the command retries. The hook `account.orders_attached` `(string $accountId, int $count)` is fired once, after the writes, only when something was attached.
 */
final class GuestOrderAttacher
{
    public const CHUNK = 200;

    public const PENDING = 'pending';

    public const ADDED = 'added';

    public const DISMISSED = 'dismissed';

    /** SEC-4a.1: the most guest orders the band lists at once (the oldest first are the next ones) */
    public const BAND_LIMIT = 20;

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly OrderEventRecorder $events,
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
                    // SEC-4a.1: an order with an order_attach_requests row is attached only by the owner's «Добави» (add()), never in bulk
                    ->whereNotExists(static fn ($q) => $q->select(DB::raw(1))->from('order_attach_requests')->whereColumn('order_attach_requests.order_id', 'orders.id'))
                    ->orderBy('id')->limit(self::CHUNK)->pluck('id');
                // VAL-4d: each order goes through the Order aggregate (its row lock, Order::attachToAccount(), the repository and an `account_attached` history event), one short
                // transaction per order. Still conditional on the order being a guest order at that moment, so even a race cannot move another account's order.
                $moved = 0;

                foreach ($ids as $orderId) {
                    $moved += $this->claim((string) $orderId, (string) $account->getKey(), $key) ? 1 : 0;
                }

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
     * SEC-4a.1: a guest placement. When a VERIFIED, not deleted account owns the order's email, record a `pending` row (one per order) for that account;
     * nothing is attached and nothing is mailed. Never throws (the checkout must not fail, nor answer differently, because an account exists). Returns
     * whether a row was written.
     */
    public function afterGuestPlacement(string $orderId, string $email): bool
    {
        try {
            $account = AccountModel::query()->where('email', IdentityKeys::email($email))->whereNotNull('email_verified_at')->first();

            if ($account === null || $account->trashed()) {
                return false;
            }

            DB::table('order_attach_requests')->insertOrIgnore([
                'order_id' => $orderId,
                'account_id' => $account->getKey(),
                'status' => self::PENDING,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return true;
        } catch (Throwable $e) {
            Log::warning('account.order_attach_request_failed', ['order_id' => $orderId, 'exception' => $e::class]);

            return false;
        }
    }

    /**
     * SEC-4a.1: the guest orders the band offers to $account: `pending` rows of THIS account whose order is still a guest order and still carries the
     * account's email key (an email changed since is not the owner's any more). Order id, placed_at, currency, total_minor only; oldest first.
     *
     * @return list<object{id: int, placed_at: string, currency: string, total_minor: int}>
     */
    public function pendingFor(AccountModel $account): array
    {
        $key = IdentityKeys::email($account->email);

        if ($key === null || $account->email_verified_at === null) {
            return [];
        }

        return $this->pendingQuery($account, $key)
            ->orderBy('orders.placed_at')->orderBy('orders.id')
            ->limit(self::BAND_LIMIT)
            ->get(['orders.id', 'orders.placed_at', 'orders.currency', 'orders.total_minor'])
            ->all();
    }

    /**
     * SEC-4a.1: «Добави към профила». Attaches order $orderId to $account only when its row is THIS account's and still `pending`, the order is still a
     * guest order and its email key is the account's. Under a row lock, one conditional update each: two presses at once attach once. False for
     * anything else (another account's row, an unknown order, a changed email, already added or dismissed).
     */
    public function add(string $orderId, AccountModel $account): bool
    {
        $key = IdentityKeys::email($account->email);

        if ($key === null || $account->email_verified_at === null) {
            return false;
        }

        $added = DB::transaction(function () use ($orderId, $account, $key): bool {
            $row = $this->pendingQuery($account, $key)->where('orders.id', $orderId)->lockForUpdate()->first(['order_attach_requests.id']);

            if ($row === null) {
                return false;
            }

            if (! $this->claimInOpenTransaction($orderId, (string) $account->getKey(), $key)) {
                return false;
            }

            DB::table('order_attach_requests')->where('id', $row->id)->update(['status' => self::ADDED, 'decided_at' => now(), 'updated_at' => now()]);

            return true;
        });

        if ($added) {
            try {
                Hook::fire('account.orders_attached', (string) $account->getKey(), 1);
            } catch (Throwable $e) {
                Log::warning('account.orders_attached_hook_failed', ['account_id' => $account->getKey(), 'exception' => $e::class]);
            }
        }

        return $added;
    }

    /** One guest order → the account, in its own transaction. False when it is no longer a guest order of this email key. */
    private function claim(string $orderId, string $accountId, string $key): bool
    {
        return DB::transaction(fn (): bool => $this->claimInOpenTransaction($orderId, $accountId, $key));
    }

    /**
     * VAL-4d: the ONE way an order gets its owner: under the order's row lock, only while it is a guest order (not anonymised) whose email key is `$key`, set through
     * Order::attachToAccount() and the repository, and recorded as an `account_attached` event in the order's history. NOT an edit: edit_revision is not bumped (the
     * order's lines, money and delivery do not change, and a staff member's open edit form must not be refused because the customer verified an email).
     * Must run inside the caller's transaction.
     */
    private function claimInOpenTransaction(string $orderId, string $accountId, string $key): bool
    {
        try {
            $order = $this->orders->findByIdForUpdate($orderId);
        } catch (InvalidArgumentException) {
            // a stored row the aggregate refuses to read (a legacy order that breaks its own rules) is skipped, never let to block the others; the id only, no email
            Log::warning('account.order_attach_unreadable', ['order_id' => $orderId]);

            return false;
        }

        if ($order === null || $order->accountId() !== null || $order->isAnonymised() || IdentityKeys::email($order->email()) !== $key) {
            return false;
        }

        $order->attachToAccount($accountId);
        $this->orders->save($order);
        $this->events->record($orderId, OrderEventType::ACCOUNT_ATTACHED, null, null, null, null, DateTimeImmutable::createFromInterface(now()));

        return true;
    }

    /** SEC-4a.1: «Не е моя». Hides the order from $account for good (the row becomes `dismissed`); the order stays a guest order. False when there is nothing to hide. */
    public function dismiss(string $orderId, AccountModel $account): bool
    {
        return DB::table('order_attach_requests')
            ->where('order_id', $orderId)
            ->where('account_id', $account->getKey())
            ->where('status', self::PENDING)
            ->update(['status' => self::DISMISSED, 'decided_at' => now(), 'updated_at' => now()]) === 1;
    }

    private function pendingQuery(AccountModel $account, string $key): \Illuminate\Database\Query\Builder
    {
        return DB::table('order_attach_requests')
            ->join('orders', 'orders.id', '=', 'order_attach_requests.order_id')
            ->where('order_attach_requests.account_id', $account->getKey())
            ->where('order_attach_requests.status', self::PENDING)
            ->whereNull('orders.account_id')
            ->where('orders.email_key', $key);
    }
}
