<?php

namespace Tests\Feature\Concurrency;

use App\Services\Exceptions\RefundCapExceededException;
use App\Services\Exceptions\RefundTransitionRefusedException;
use App\Services\GuestOrderAttacher;
use App\Services\MoneyOnlyRefunder;
use App\Services\MoneyOnlyRefundRequest;
use App\Services\RefundStatusChanger;
use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use DateTimeImmutable;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\Exceptions\InsufficientStockException;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\IdentityKeys;
use EasyCo\Payment\Enums\RefundChannel;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\InsertsCustomerOrders;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Concerns\RacesTwoSessions;
use Tests\Feature\Shipments\FakeVoucherGateway;
use Tests\TestCase;

/**
 * SEC-5b (rights review 2026-12-11, F2): «lock, then read and decide» everywhere money, stock or a one-of-a-kind row is decided.
 * Session A has ALREADY made a plain read when session B performs and commits the same operation; A's own attempt must then be
 * refused. (The real services take their lock as the first statement, so for them this is a harder case than production: it is
 * the case where something earlier in the transaction had already fixed a REPEATABLE READ snapshot.)
 *
 * «both levels» cases also run with session A forced to REPEATABLE READ: there the deciding read must hold by itself (a locking
 * read, an atomic conditional UPDATE or a unique key). The refund cap is decided by plain sums under an order lock that is the
 * transaction's first statement (LockIsFirstStatementTest pins that), so it runs as configured only.
 */
class LockThenReadRaceTest extends TestCase
{
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use InsertsCustomerOrders;
    use MakesPickupPointOrders;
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
    public static function bothLevels(): array
    {
        return ['as configured' => [false], 'session A at REPEATABLE READ' => [true]];
    }

    private function goodwill(int $minor): MoneyOnlyRefundRequest
    {
        return new MoneyOnlyRefundRequest(shipping: $this->eur(0), adjustment: $this->eur($minor), reason: 'goodwill', channel: RefundChannel::CASH);
    }

    // ---- refunds ------------------------------------------------------------------------------------------------------------------

    public function test_two_refunds_cannot_together_exceed_what_the_payment_holds(): void
    {
        $this->actingAsAdministrator();
        $order = $this->refundableOrder([['quantity' => 1, 'unit' => 5000]]);

        $this->openSnapshotOnA();
        $this->assertSame(0, DB::table('payment_refunds')->count(), 'A has seen no refund yet');

        $this->committedOnB(fn () => app(MoneyOnlyRefunder::class)->record($order['orderId'], $this->goodwill(3000), $this->at()));

        try {
            app(MoneyOnlyRefunder::class)->record($order['orderId'], $this->goodwill(3000), $this->at());
            $this->fail('A refunded 3000 more on a payment of 5000 that already had 3000 refunded.');
        } catch (RefundCapExceededException $e) {
            $this->assertSame(RefundCapExceededException::TOTAL, $e->cap());
            $this->assertSame(2000, $e->room()->minorValue(), 'the room left after B');
        } finally {
            DB::rollBack();
        }

        $this->assertSame([3000], DB::table('payment_refunds')->pluck('amount_minor')->map(fn ($v): int => (int) $v)->all());
    }

    #[DataProvider('bothLevels')]
    public function test_an_owed_refund_paid_out_meanwhile_cannot_also_be_cancelled(bool $repeatableRead): void
    {
        $this->actingAsAdministrator();
        $order = $this->refundableOrder([['quantity' => 1, 'unit' => 5000]]);
        $refundId = (string) app(MoneyOnlyRefunder::class)->record($order['orderId'], $this->goodwill(1000), $this->at())->refund()?->id();
        $this->assertSame('owed', DB::table('payment_refunds')->where('id', $refundId)->value('status'));

        $this->openSnapshotOnA($repeatableRead);
        $this->assertSame('owed', DB::table('payment_refunds')->where('id', $refundId)->value('status'));

        $this->committedOnB(fn () => app(RefundStatusChanger::class)->markPaidOut($refundId, $this->at(), 'CASH-1', null, $this->at()));

        try {
            app(RefundStatusChanger::class)->cancelOwed($refundId, 'withdrawn', $this->at());
            $this->fail('A cancelled a refund B had already paid out.');
        } catch (RefundTransitionRefusedException) {
            // refused: the refund A reads under the lock is the paid-out one
        } finally {
            DB::rollBack();
        }

        $this->assertSame('paid_out', DB::table('payment_refunds')->where('id', $refundId)->value('status'));
        $this->assertSame(0, DB::table('order_events')->where('type', 'refund_cancelled')->count());
    }

    // ---- stock --------------------------------------------------------------------------------------------------------------------

    #[DataProvider('bothLevels')]
    public function test_the_last_unit_of_stock_is_not_sold_twice(bool $repeatableRead): void
    {
        $variationId = $this->variationWithStock(1);

        $this->openSnapshotOnA($repeatableRead);
        $this->assertSame(1, (int) DB::table('stock_levels')->where('variation_id', $variationId)->value('quantity'), 'A has seen one unit');

        // the checkout's stock step (CheckoutOrchestrator step 7), for one unit
        $this->committedOnB(fn () => app(StockLevelRepository::class)->decrease($variationId, 1));

        try {
            app(StockLevelRepository::class)->decrease($variationId, 1);
            $this->fail('A took the unit B had already taken.');
        } catch (InsufficientStockException) {
            // the conditional UPDATE reads the committed row, not A's snapshot
        } finally {
            DB::rollBack();
        }

        $this->assertSame(0, $this->stockOf($variationId));
    }

    // ---- vouchers -----------------------------------------------------------------------------------------------------------------

    #[DataProvider('bothLevels')]
    public function test_one_order_does_not_get_two_vouchers(bool $repeatableRead): void
    {
        $this->enableBoxNow();
        $gateway = new FakeVoucherGateway;
        $gateway->answerCreate(FakeVoucherGateway::created(['1111111111'], 'REQ-B'))->answerCreate(FakeVoucherGateway::created(['2222222222'], 'REQ-A'));
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), $gateway);

        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: OrderStatus::CONFIRMED, settle: false)['orderId'];
        $this->deliverToPickupPoint($orderId);
        DB::table('order_pickup_points')->insert([
            'order_id' => $orderId, 'point_id' => null, 'carrier_code' => 'boxnow', 'external_ref' => '5365', 'kind' => 'locker',
            'name' => 'Test Locker 1', 'address_line' => 'Test street 1', 'settlement_name' => 'Sofia', 'postcode' => '1000', 'created_at' => now(),
        ]);
        $payment = Payment::create($orderId, 'cash_on_delivery', Money::fromMinorUnits(2550, 'EUR'), PaymentStatus::PENDING);
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));
        app(PaymentRepository::class)->save($payment);
        $sender = ['sender_name' => 'Shop Test Ltd', 'sender_phone' => '+359 2 123 4567', 'sender_email' => 'shop@example.test'];

        $this->openSnapshotOnA($repeatableRead);
        $this->assertSame(0, DB::table('shipments')->where('order_id', $orderId)->count(), 'A has seen no voucher yet');

        $b = $this->committedOnB(fn (): ShipmentResult => app(ShipmentService::class)->create($orderId, 'boxnow', '2', '2', $sender, 7));
        $this->assertFalse($b->isRefused(), 'B creates the voucher');

        try {
            $a = app(ShipmentService::class)->create($orderId, 'boxnow', '2', '2', $sender, 7);
        } finally {
            DB::rollBack();
        }

        $this->assertTrue($a->isRefused(), 'A must not create a second voucher for the order');
        $this->assertSame(ShipmentResult::REFUSAL_ALREADY_LIVE, $a->code);
        $this->assertCount(1, $gateway->creates, 'the courier was asked once');
        $this->assertSame(1, DB::table('shipments')->where('order_id', $orderId)->count());
    }

    // ---- guest orders -------------------------------------------------------------------------------------------------------------

    #[DataProvider('bothLevels')]
    public function test_two_presses_of_add_attach_a_guest_order_once(bool $repeatableRead): void
    {
        $email = 'owner@example.com';
        $accountId = $this->insertAccount($email);
        $orderId = $this->insertOrder(['email' => $email, 'country' => 'BG', 'city' => 'Sofia', 'address_line_1' => 'ul. Vitosha 1']);
        DB::table('order_attach_requests')->insert(['order_id' => $orderId, 'account_id' => $accountId, 'status' => GuestOrderAttacher::PENDING, 'created_at' => now(), 'updated_at' => now()]);
        $fired = 0;
        \EasyCo\Extensibility\Hook::action('account.orders_attached', function () use (&$fired): void {
            $fired++;
        });

        $this->openSnapshotOnA($repeatableRead);
        $this->assertSame(GuestOrderAttacher::PENDING, DB::table('order_attach_requests')->where('order_id', $orderId)->value('status'));

        $this->assertTrue($this->committedOnB(fn (): bool => app(GuestOrderAttacher::class)->add((string) $orderId, AccountModel::query()->findOrFail($accountId))));

        try {
            $second = app(GuestOrderAttacher::class)->add((string) $orderId, AccountModel::query()->findOrFail($accountId));
        } finally {
            DB::rollBack();
        }

        $this->assertFalse($second, 'the second press attaches nothing');
        $this->assertSame($accountId, (int) DB::table('orders')->where('id', $orderId)->value('account_id'));
        $this->assertSame(GuestOrderAttacher::ADDED, DB::table('order_attach_requests')->where('order_id', $orderId)->value('status'));
        $this->assertSame(IdentityKeys::email($email), DB::table('orders')->where('id', $orderId)->value('email_key'));
        $this->assertSame(1, $fired, 'account.orders_attached fired once, for B');
    }
}
