<?php

namespace Tests\Feature\Concurrency;

use App\Enums\ProviderPaymentOutcome;
use App\Services\Exceptions\NonOfflineRefundAdapterException;
use App\Services\OrderStatusChanger;
use App\Services\ProviderPaymentRecorder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\OpensPaymentSessions;
use Tests\Concerns\RacesTwoSessions;
use Tests\Support\FakeOnlinePayment;
use Tests\TestCase;

/**
 * PAY-3: two real database sessions and real commits (Tests\Concerns\RacesTwoSessions says how the race is made). A provider often tells
 * the same news twice at once, and staff can cancel the order in the same second.
 */
class ProviderPaymentRaceTest extends TestCase
{
    use BuildsRefundableOrders;
    use OpensPaymentSessions;
    use RacesTwoSessions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRace();
        FakeOnlinePayment::install($this->app);
        $this->actingAsAdministrator();
    }

    protected function tearDown(): void
    {
        $this->tearDownRace();
        parent::tearDown();
        $this->assertRaceLeftDatabaseClean();
    }

    /** @return array<string, array{bool}> */
    public static function bothLevels(): array
    {
        return ['as configured' => [false], 'session A at REPEATABLE READ' => [true]];
    }

    private function recorder(): ProviderPaymentRecorder
    {
        return app(ProviderPaymentRecorder::class);
    }

    #[DataProvider('bothLevels')]
    public function test_the_same_news_twice_at_once_is_one_capture(bool $repeatableRead): void
    {
        $order = $this->onlineOrderWithSession();

        $this->openSnapshotOnA($repeatableRead);
        $this->assertSame('pending', DB::table('payments')->where('id', $order['payment']->id())->value('status'), 'A has seen an unpaid payment');

        $this->assertSame(ProviderPaymentOutcome::CAPTURED, $this->committedOnB(fn (): ProviderPaymentOutcome => $this->recorder()->record($order['fact'])));
        $this->assertSame(ProviderPaymentOutcome::ALREADY_RECORDED, $this->recorder()->record($order['fact']));
        DB::commit();

        $this->assertSame(1, DB::table('payments')->where('status', 'captured')->count());
        $this->assertSame(1, DB::table('order_events')->where('type', 'payment_captured')->count());
    }

    #[DataProvider('bothLevels')]
    public function test_money_that_meets_a_cancelled_order_is_unmatched(bool $repeatableRead): void
    {
        $order = $this->onlineOrderWithSession();

        $this->openSnapshotOnA($repeatableRead);
        $this->assertSame('placed', DB::table('orders')->where('id', $order['orderId'])->value('status'), 'A has seen an open order');

        $this->committedOnB(fn () => app(OrderStatusChanger::class)->cancel($order['orderId'], $this->at()));
        $this->assertSame(ProviderPaymentOutcome::UNMATCHED, $this->recorder()->record($order['fact']));
        DB::commit();

        $this->assertSame('cancelled', DB::table('orders')->where('id', $order['orderId'])->value('status'));
        $this->assertSame(0, DB::table('payments')->where('status', 'captured')->count());
        $this->assertSame('order_closed', DB::table('payment_sessions')->sole()->unmatched_reason);
    }

    public function test_a_cancel_that_meets_captured_money_is_refused(): void
    {
        $order = $this->onlineOrderWithSession();

        $this->openSnapshotOnA();
        $this->assertSame('pending', DB::table('payments')->where('id', $order['payment']->id())->value('status'), 'A has seen an unpaid payment');
        $this->assertSame(ProviderPaymentOutcome::CAPTURED, $this->committedOnB(fn (): ProviderPaymentOutcome => $this->recorder()->record($order['fact'])));

        try {
            app(OrderStatusChanger::class)->cancel($order['orderId'], $this->at());
            $this->fail('A cancelled an order B had just recorded as paid.');
        } catch (NonOfflineRefundAdapterException) {
            // refused: the payments are read under the lock
        } finally {
            DB::rollBack();
        }

        $this->assertSame('placed', DB::table('orders')->where('id', $order['orderId'])->value('status'));
        $this->assertSame(1, DB::table('payments')->where('status', 'captured')->count());
    }

    /** A real wait: B holds the order lock while A asks for it, so the two cannot both decide. */
    public function test_the_door_waits_for_the_order_lock(): void
    {
        $order = $this->onlineOrderWithSession();
        $other = DB::connection($this->otherSession);
        $other->beginTransaction();
        $other->table('orders')->where('id', $order['orderId'])->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $this->recorder()->record($order['fact']);
            $this->fail('A decided without the order lock.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1], 'A waited for the lock and gave up');
        } finally {
            $other->rollBack();
        }

        $this->assertSame(ProviderPaymentOutcome::CAPTURED, $this->recorder()->record($order['fact']), 'the provider asks again, and the money is recorded');
    }
}
