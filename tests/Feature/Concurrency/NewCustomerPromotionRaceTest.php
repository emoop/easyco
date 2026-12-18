<?php

namespace Tests\Feature\Concurrency;

use App\Services\Exceptions\PromotionNoLongerValidException;
use App\Services\PromotionCustomer;
use App\Services\PromotionCustomerHistory;
use App\Services\PromotionRedeemer;
use DateTimeImmutable;
use EasyCo\Promotions\Contracts\PromotionRepository;
use EasyCo\Promotions\Enums\PromotionDiscountType;
use EasyCo\Promotions\Promotion;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InsertsCustomerOrders;
use Tests\Concerns\RacesTwoSessions;
use Tests\TestCase;

/**
 * VAL-1 point 3 (VAL-0 #1): a «new customers only» code under two simultaneous FIRST orders of the same new customer. Both checkouts ran
 * the soft check before either committed, so both saw «no previous order». PromotionRedeemer must re-check the rule under the promotion's
 * row lock with a LOCKING read (PromotionCustomerHistory::hasPreviousOrdersForShare(), which leaves out the order being placed itself):
 * exactly one order gets the discount, the other gets the normal «code no longer valid» answer (PromotionNoLongerValidException).
 *
 * Each case runs as configured (READ COMMITTED) and with session A forced to REPEATABLE READ, where only a locking read sees B's order.
 */
class NewCustomerPromotionRaceTest extends TestCase
{
    use InsertsCustomerOrders;
    use RacesTwoSessions;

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
    public static function isolation(): array
    {
        return ['as configured' => [false], 'session A at REPEATABLE READ' => [true]];
    }

    private function newCustomersOnlyCode(): Promotion
    {
        $promotion = Promotion::create(
            code: 'NEWC'.strtoupper(bin2hex(random_bytes(4))),
            discountType: PromotionDiscountType::PERCENTAGE,
            percentageBasisPoints: 1000,
            minimumSpend: null,
            newCustomersOnly: true,
        );
        app(PromotionRepository::class)->save($promotion);

        return $promotion;
    }

    /** One checkout's tail: its own order (inserted in its transaction, as placement does), then the locked redemption. */
    private function checkout(Promotion $promotion, ?int $accountId, string $email, string $phone): void
    {
        $orderId = (string) $this->insertOrder(['email' => $email, 'phone' => $phone, 'phone_key' => \App\Services\PhoneKeys::for($phone, 'BG'), 'account_id' => $accountId]);

        app(PromotionRedeemer::class)->redeemAtomically($promotion, $orderId, PromotionCustomer::of($accountId === null ? null : (string) $accountId, $email, $phone, 'BG'), new DateTimeImmutable());
    }

    /** @return ?string A's refusal reason, or null when A also got the discount */
    private function race(Promotion $promotion, array $a, array $b, bool $repeatableRead): ?string
    {
        $this->openSnapshotOnA($repeatableRead);
        // A's soft check, inside A's snapshot: still a new customer
        $this->assertFalse(app(PromotionCustomerHistory::class)->hasPreviousOrders(PromotionCustomer::of($a[0] === null ? null : (string) $a[0], $a[1], $a[2], 'BG')));

        $this->committedOnB(fn () => $this->checkout($promotion, ...$b));

        try {
            $this->checkout($promotion, ...$a);

            return null;
        } catch (PromotionNoLongerValidException $e) {
            return $e->reason();
        } finally {
            DB::rollBack();
        }
    }

    #[DataProvider('isolation')]
    public function test_the_same_new_account_placing_two_first_orders_at_once_gets_the_discount_once(bool $repeatableRead): void
    {
        $promotion = $this->newCustomersOnlyCode();
        $account = $this->insertAccount('race-'.bin2hex(random_bytes(3)).'@example.com');

        $refusal = $this->race($promotion, [$account, 'one@example.com', '+359888100001'], [$account, 'two@example.com', '+359888100002'], $repeatableRead);

        $this->assertSame('new_customers_only', $refusal, 'the second first order must see the first one, committed while it waited on the lock');
        $this->assertSame(1, DB::table('promotion_redemptions')->where('promotion_id', $promotion->id())->count());
    }

    #[DataProvider('isolation')]
    public function test_the_same_guest_email_placing_two_first_orders_at_once_gets_the_discount_once(bool $repeatableRead): void
    {
        $promotion = $this->newCustomersOnlyCode();

        $refusal = $this->race($promotion, [null, 'Guest.Race@Example.com', '+359888100011'], [null, 'guest.race@example.com', '+359888100012'], $repeatableRead);

        $this->assertSame('new_customers_only', $refusal);
        $this->assertSame(1, DB::table('promotion_redemptions')->where('promotion_id', $promotion->id())->count());
    }

    #[DataProvider('isolation')]
    public function test_the_same_guest_phone_placing_two_first_orders_at_once_gets_the_discount_once(bool $repeatableRead): void
    {
        $promotion = $this->newCustomersOnlyCode();

        $refusal = $this->race($promotion, [null, 'phone-a@example.com', '+359 888 100 021'], [null, 'phone-b@example.com', '0888100021'], $repeatableRead);

        $this->assertSame('new_customers_only', $refusal);
        $this->assertSame(1, DB::table('promotion_redemptions')->where('promotion_id', $promotion->id())->count());
    }

    #[DataProvider('isolation')]
    public function test_two_different_new_customers_at_once_both_get_the_discount(bool $repeatableRead): void
    {
        $promotion = $this->newCustomersOnlyCode();

        $this->openSnapshotOnA($repeatableRead);
        $this->committedOnB(fn () => $this->checkout($promotion, null, 'first.person@example.com', '+359888100031'));

        try {
            // the order being placed is the customer's own, never a «previous» one
            $this->checkout($promotion, null, 'second.person@example.com', '+359888100032');
            // a locking count: a plain one inside A's REPEATABLE READ snapshot would not see B's row
            $this->assertSame(2, DB::table('promotion_redemptions')->where('promotion_id', $promotion->id())->sharedLock()->count());
        } finally {
            DB::rollBack();
        }
    }
}
