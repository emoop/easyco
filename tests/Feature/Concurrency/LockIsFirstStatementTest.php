<?php

namespace Tests\Feature\Concurrency;

use App\Services\MoneyOnlyRefunder;
use App\Services\MoneyOnlyRefundRequest;
use App\Services\OrderPaymentConfirmer;
use App\Services\OrderStatusChanger;
use App\Services\RefundRequest;
use Closure;
use DateTimeImmutable;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Enums\RefundChannel;
use EasyCo\Payment\Payment;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\TestCase;

/**
 * SEC-5b: where money is decided by PLAIN reads under the order lock (the refund caps, the payment's «already settled»), what makes
 * those reads current is that THE LOCK IS THE TRANSACTION'S FIRST STATEMENT: under REPEATABLE READ the snapshot is fixed by the first
 * plain read, which then comes after the lock was granted. This pins that order — a plain read slipped in before the lock fails here.
 * (The sessions also run at READ COMMITTED, config/database.php; this is the second layer.)
 *
 * MySQL / MariaDB only: the lock is recognised by its `for update` (the SQLite grammar writes no lock at all).
 */
class LockIsFirstStatementTest extends TestCase
{
    use BuildsRefundableOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('SEC-5b: the order lock is recognised by its SQL `for update`, which only the MySQL/MariaDB grammar writes.');
        }

        $this->actingAsAdministrator();
    }

    /** The first statement $work runs inside the FIRST transaction it opens. */
    private function firstStatementInsideTheTransaction(Closure $work): string
    {
        $log = [];
        Event::listen(TransactionBeginning::class, function () use (&$log): void {
            $log[] = 'BEGIN';
        });
        DB::listen(function (QueryExecuted $query) use (&$log): void {
            $log[] = $query->sql;
        });

        $work();

        $begin = array_search('BEGIN', $log, true);
        $this->assertNotFalse($begin, 'the operation opened a transaction');

        foreach (array_slice($log, $begin + 1) as $entry) {
            if ($entry !== 'BEGIN') {
                return $entry;
            }
        }

        $this->fail('nothing ran inside the transaction');
    }

    private function assertOrderLock(string $sql): void
    {
        $this->assertMatchesRegularExpression('/^select .* from `orders` where .*for update$/i', $sql, 'the first statement must be the order row lock');
    }

    public function test_a_money_only_refund_takes_the_order_lock_first(): void
    {
        $order = $this->refundableOrder([['quantity' => 1, 'unit' => 5000]]);

        $this->assertOrderLock($this->firstStatementInsideTheTransaction(fn () => app(MoneyOnlyRefunder::class)->record(
            $order['orderId'],
            new MoneyOnlyRefundRequest(shipping: $this->eur(0), adjustment: $this->eur(1000), reason: 'goodwill', channel: RefundChannel::CASH),
            $this->at(),
        )));
    }

    public function test_a_cancel_with_a_refund_takes_the_order_lock_first(): void
    {
        $order = $this->refundableOrder([['quantity' => 1, 'unit' => 5000]], restockable: false);

        $this->assertOrderLock($this->firstStatementInsideTheTransaction(fn () => app(OrderStatusChanger::class)->cancel(
            $order['orderId'],
            $this->at(),
            null,
            [$order['saleLineIds'][0] => false],
            new RefundRequest(channel: RefundChannel::CASH),
        )));
        $this->assertSame(1, DB::table('payment_refunds')->count(), 'the cancel went through the refund caps');
    }

    public function test_marking_a_payment_as_received_takes_the_order_lock_first(): void
    {
        $order = $this->refundableOrder([['quantity' => 1, 'unit' => 5000]], status: \EasyCo\Order\Enums\OrderStatus::CONFIRMED, settle: false);
        $payment = Payment::create($order['orderId'], 'cash_on_delivery', $this->eur(5000), PaymentStatus::PENDING);
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));
        app(PaymentRepository::class)->save($payment);

        $this->assertOrderLock($this->firstStatementInsideTheTransaction(fn () => app(OrderPaymentConfirmer::class)->confirm((string) $payment->id(), $this->at())));
        $this->assertNotNull(DB::table('payments')->where('id', $payment->id())->value('confirmed_at'));
    }
}
