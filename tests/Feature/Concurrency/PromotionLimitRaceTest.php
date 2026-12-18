<?php

namespace Tests\Feature\Concurrency;

use App\Services\Exceptions\PromotionNoLongerValidException;
use App\Services\PromotionCustomer;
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
 * SEC-5b (rights review 2026-12-11, F2): the promotion limits under two simultaneous checkouts. The checkout transaction starts with
 * plain reads (the cart, the soft promotion check), so its snapshot is older than the promotion lock PromotionRedeemer takes; the
 * counts that decide after that lock must still see a redemption another checkout committed meanwhile.
 *
 * Every case runs twice: on the connection as configured (READ COMMITTED, config/database.php) and with session A forced back to
 * REPEATABLE READ — the second proves the LOCKING counts in PromotionRedeemer close the race on their own.
 */
class PromotionLimitRaceTest extends TestCase
{
    use InsertsCustomerOrders;
    use RacesTwoSessions;

    private static int $codes = 0;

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

    private function promotion(?int $total = null, ?int $perCustomer = null): Promotion
    {
        $promotion = Promotion::create(
            code: 'RACE'.(++self::$codes).strtoupper(bin2hex(random_bytes(3))),
            discountType: PromotionDiscountType::PERCENTAGE,
            percentageBasisPoints: 1000,
            minimumSpend: null,
            newCustomersOnly: false,
            usageLimitTotal: $total,
            usageLimitPerCustomer: $perCustomer,
        );
        app(PromotionRepository::class)->save($promotion);

        return $promotion;
    }

    /** One checkout's tail: its own order (inserted in the same transaction, as placement does), then the locked redemption. */
    private function checkout(Promotion $promotion, string $email, string $phone): void
    {
        $orderId = (string) $this->insertOrder(['email' => $email, 'phone' => $phone, 'phone_key' => \App\Services\PhoneKeys::for($phone, 'BG')]);

        app(PromotionRedeemer::class)->redeemAtomically($promotion, $orderId, PromotionCustomer::of(null, $email, $phone, 'BG'), new DateTimeImmutable());
    }

    /** B checks out and commits while A's checkout is already under way; A then reaches the locked check. Returns A's refusal reason, or null. */
    private function raceTwoCheckouts(Promotion $promotion, array $a, array $b, bool $repeatableRead): ?string
    {
        $this->openSnapshotOnA($repeatableRead);
        // A's soft check, a plain count inside A's snapshot: the code is still free
        $this->assertSame(0, DB::table('promotion_redemptions')->where('promotion_id', $promotion->id())->count());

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
    public function test_a_single_use_code_is_not_redeemed_twice_by_two_simultaneous_checkouts(bool $repeatableRead): void
    {
        $promotion = $this->promotion(total: 1);

        $refusal = $this->raceTwoCheckouts($promotion, ['a@example.com', '+359888000001'], ['b@example.com', '+359888000002'], $repeatableRead);

        $this->assertSame('usage_limit_reached', $refusal, 'the second checkout must see the redemption the first one committed');
        $this->assertSame(1, DB::table('promotion_redemptions')->where('promotion_id', $promotion->id())->count());
    }

    #[DataProvider('isolation')]
    public function test_a_total_limit_is_not_exceeded_by_a_checkout_that_started_before_the_last_free_use_was_taken(bool $repeatableRead): void
    {
        $promotion = $this->promotion(total: 3);
        $this->checkout($promotion, 'first@example.com', '+359888000011');
        $this->checkout($promotion, 'second@example.com', '+359888000012');

        $this->openSnapshotOnA($repeatableRead);
        $this->assertSame(2, DB::table('promotion_redemptions')->where('promotion_id', $promotion->id())->count(), 'one use is still free for A');

        $this->committedOnB(fn () => $this->checkout($promotion, 'b@example.com', '+359888000013'));

        try {
            $this->checkout($promotion, 'a@example.com', '+359888000014');
            $this->fail('A redeemed a fourth use of a code limited to three.');
        } catch (PromotionNoLongerValidException $e) {
            $this->assertSame('usage_limit_reached', $e->reason());
        } finally {
            DB::rollBack();
        }

        $this->assertSame(3, DB::table('promotion_redemptions')->where('promotion_id', $promotion->id())->count());
    }

    #[DataProvider('isolation')]
    public function test_a_once_per_customer_code_is_not_redeemed_twice_by_the_same_email_in_two_simultaneous_guest_checkouts(bool $repeatableRead): void
    {
        $promotion = $this->promotion(perCustomer: 1);

        // the same person (the email, in another case), two phones: only the email key ties them
        $refusal = $this->raceTwoCheckouts($promotion, ['Guest@Example.com', '+359888000021'], ['guest@example.com', '+359888000022'], $repeatableRead);

        $this->assertSame('usage_limit_per_customer_reached', $refusal);
        $this->assertSame(1, DB::table('promotion_redemptions')->where('promotion_id', $promotion->id())->count());
    }

    #[DataProvider('isolation')]
    public function test_a_once_per_customer_code_is_not_redeemed_twice_by_the_same_phone_in_two_simultaneous_guest_checkouts(bool $repeatableRead): void
    {
        $promotion = $this->promotion(perCustomer: 1);

        // two emails, the same phone written two ways: only the phone key ties them
        $refusal = $this->raceTwoCheckouts($promotion, ['one@example.com', '+359 888 000 031'], ['two@example.com', '0888000031'], $repeatableRead);

        $this->assertSame('usage_limit_per_customer_reached', $refusal);
        $this->assertSame(1, DB::table('promotion_redemptions')->where('promotion_id', $promotion->id())->count());
    }

    public function test_session_a_runs_at_read_committed_as_configured(): void
    {
        $this->assertSame('READ-COMMITTED', $this->isolationOfA());
        $this->assertSame('READ-COMMITTED', (string) DB::connection($this->otherSession)->selectOne('SELECT @@transaction_isolation AS level')->level);
    }
}
