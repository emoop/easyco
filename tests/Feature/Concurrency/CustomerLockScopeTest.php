<?php

namespace Tests\Feature\Concurrency;

use App\Services\PromotionCustomer;
use App\Services\PromotionCustomerHistory;
use App\Services\PromotionRedeemer;
use Closure;
use DateTimeImmutable;
use EasyCo\Promotions\Contracts\PromotionRepository;
use EasyCo\Promotions\Enums\PromotionDiscountType;
use EasyCo\Promotions\Promotion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InsertsCustomerOrders;
use Tests\Concerns\RacesTwoSessions;
use Tests\TestCase;

/**
 * VAL-1.1 point 1: the two LOCKING reads of PromotionCustomerHistory (redemptionsForShare — SEC-5b, hasPreviousOrdersForShare — VAL-1)
 * must lock only the rows of THE customer they ask about (account, email key, phone key — each an index lookup), never scan the table:
 * a scanning locking read waits on every row another transaction holds, so one customer's checkout would make every other customer's
 * checkout wait for it, and time out (1205) under load.
 *
 * Session A places an order for customer X and does NOT commit (a plain order, or one that redeems the same promotion through the real
 * PromotionRedeemer). Session B — innodb_lock_wait_timeout = 1 — then runs both locking reads:
 *  - for a DIFFERENT customer Y: B answers at once, no 1205;
 *  - for X itself: B waits for A (1205 here). Expected, and it stays: that wait is what makes the re-check correct.
 *
 * As configured (READ COMMITTED, the app's isolation level): no gap locks, so an index lookup touches only the matching rows.
 */
class CustomerLockScopeTest extends TestCase
{
    use InsertsCustomerOrders;
    use RacesTwoSessions;

    private const LOCK_WAIT_TIMEOUT = 1205;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRace();
    }

    protected function tearDown(): void
    {
        $this->tearDownRace();
        parent::tearDown();
        $this->assertRaceLeftDatabaseClean();
    }

    /** @return array<string, array{bool}> */
    public static function ordersOfA(): array
    {
        return ['A places a plain order' => [false], 'A places an order that redeems the same promotion' => [true]];
    }

    private function promotion(): Promotion
    {
        $promotion = Promotion::create(
            code: 'LOCK'.strtoupper(bin2hex(random_bytes(4))),
            discountType: PromotionDiscountType::PERCENTAGE,
            percentageBasisPoints: 1000,
            minimumSpend: null,
        );
        app(PromotionRepository::class)->save($promotion);

        return $promotion;
    }

    /** @return array{0: PromotionCustomer, 1: array{email: string, phone: string, account_id: int}} */
    private function customer(string $name, string $phone): array
    {
        $email = $name.'-'.bin2hex(random_bytes(3)).'@example.com';
        $account = $this->insertAccount($email);

        return [PromotionCustomer::of((string) $account, $email, $phone), ['email' => $email, 'phone' => $phone, 'account_id' => $account]];
    }

    /** Committed history: other customers' orders and redemptions of the same promotion, so the tables are not empty. */
    private function committedHistory(Promotion $promotion): void
    {
        for ($i = 0; $i < 6; $i++) {
            $orderId = (string) $this->insertOrder(['email' => "earlier{$i}-".bin2hex(random_bytes(2)).'@example.com', 'phone' => '+3598881'.str_pad((string) (40000 + $i), 5, '0', STR_PAD_LEFT)]);
            $i % 2 === 0 && app(PromotionRedeemer::class)->redeemAtomically($promotion, $orderId, PromotionCustomer::of(null, "earlier{$i}@example.com"), new DateTimeImmutable());
        }
    }

    /** Session A: X's order, inserted in A's open transaction (and, $redeems, its redemption of $promotion) — not committed. */
    private function aPlacesAnOrderFor(array $x, Promotion $promotion, bool $redeems): void
    {
        DB::beginTransaction();
        $orderId = (string) $this->insertOrder($x);

        $redeems && app(PromotionRedeemer::class)->redeemAtomically($promotion, $orderId, PromotionCustomer::of((string) $x['account_id'], $x['email'], $x['phone']), new DateTimeImmutable());
    }

    /**
     * Session B, lock wait timeout 1 s: one locking read in a transaction of its own, rolled back.
     *
     * @return array{error: ?int, seconds: float}
     */
    private function onB(Closure $read): array
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection($this->otherSession);
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $started = microtime(true);
        $error = null;

        try {
            DB::transaction(static function () use ($read): void {
                $read(app(PromotionCustomerHistory::class));
            });
        } catch (QueryException $e) {
            $error = (int) ($e->errorInfo[1] ?? 0);
        } finally {
            DB::setDefaultConnection($default);
        }

        return ['error' => $error, 'seconds' => microtime(true) - $started];
    }

    /** @return array<string, Closure(PromotionCustomerHistory): mixed> */
    private function lockingReads(Promotion $promotion, PromotionCustomer $customer): array
    {
        return [
            'redemptionsForShare' => static fn (PromotionCustomerHistory $history) => $history->redemptionsForShare($promotion->id(), $customer),
            'hasPreviousOrdersForShare' => static fn (PromotionCustomerHistory $history) => $history->hasPreviousOrdersForShare($customer, '999999999'),
        ];
    }

    #[DataProvider('ordersOfA')]
    public function test_a_different_customer_does_not_wait_for_an_uncommitted_order(bool $redeems): void
    {
        $promotion = $this->promotion();
        $this->committedHistory($promotion);
        [, $x] = $this->customer('x', '+359888200001');
        [$y] = $this->customer('y', '+359888200002');

        $this->aPlacesAnOrderFor($x, $promotion, $redeems);

        try {
            foreach ($this->lockingReads($promotion, $y) as $name => $read) {
                $b = $this->onB($read);
                $this->assertNull($b['error'], "{$name} for customer Y waited on customer X's uncommitted order (error {$b['error']} after ".round($b['seconds'], 2).' s): it locks more than Y\'s own rows');
                $this->assertLessThan(0.5, $b['seconds'], "{$name} for customer Y must answer at once");
            }
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_same_customer_waits_for_the_uncommitted_order(): void
    {
        $promotion = $this->promotion();
        $this->committedHistory($promotion);
        [$customerX, $x] = $this->customer('x', '+359888200011');

        $this->aPlacesAnOrderFor($x, $promotion, true);

        try {
            foreach ($this->lockingReads($promotion, $customerX) as $name => $read) {
                $this->assertSame(self::LOCK_WAIT_TIMEOUT, $this->onB($read)['error'], "{$name} for customer X must wait for X's uncommitted order: that wait is what makes the locked re-check correct");
            }

            // the same customer through each key alone: the account, the email key, the phone key
            foreach ([
                'account' => PromotionCustomer::of((string) $x['account_id']),
                'email key' => PromotionCustomer::of(null, strtoupper($x['email'])),
                'phone key' => PromotionCustomer::of(null, null, $x['phone']),
            ] as $key => $sameCustomer) {
                $this->assertSame(self::LOCK_WAIT_TIMEOUT, $this->onB($this->lockingReads($promotion, $sameCustomer)['hasPreviousOrdersForShare'])['error'], "X found by the {$key} alone must wait as well");
            }
        } finally {
            DB::rollBack();
        }
    }
}
