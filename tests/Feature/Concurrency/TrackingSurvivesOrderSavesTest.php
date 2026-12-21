<?php

namespace Tests\Feature\Concurrency;

use App\Services\OrderEditor;
use App\Services\OrderPromotionCodeChange;
use App\Services\OrderStatusChanger;
use App\Services\OrderTrackingRecorder;
use Closure;
use DateTimeImmutable;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\Order;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\RacesTwoSessions;
use Tests\TestCase;

/**
 * VAL-4d.1: since VAL-4d OrderRepository::save() writes `tracking_number` (and the manual-price mark) from the loaded aggregate, so a save that
 * loaded the order WITHOUT the row lock could write a stale null back over a number recorded in between. Every save path loads with
 * findByIdForUpdate inside its own transaction (OrderSaveCallersTest pins the list); this proves it on the REAL paths, at run time.
 *
 * The window is «after the load, before the save». A spy around the real repository records every load and save with the transaction level they
 * ran at, and right after the path's first locked load lets session B (a second connection, real commit, lock wait of 1 s) write a tracking number:
 *  - on a path that locks, B is BLOCKED (error 1205) — it can only land after A's transaction ends, so nothing can be overwritten;
 *  - every save is preceded by a locked load of the same order, and both ran inside a transaction.
 * The control shows the loss the lock prevents: a plain load, B's number in between, the same save — and the number is gone.
 */
class TrackingSurvivesOrderSavesTest extends TestCase
{
    use BuildsRefundableOrders;
    use RacesTwoSessions;

    private const NUMBER = '1234567890';

    /** @var list<array{string, string, int}> [kind, order id, transaction level] in the order they happened */
    private array $log = [];

    /** true / false once B has tried: was it refused by the lock wait? null = B never got the chance (no locked load happened) */
    private ?bool $bWasBlocked = null;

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

    /** The real repository, seen: after its first findByIdForUpdate (or findById when $afterPlainLoad) session B writes the number. */
    private function spyOnTheRepository(bool $afterPlainLoad = false): void
    {
        $real = app(OrderRepository::class);
        $test = $this;
        $armed = true;

        $bWrites = function (string $orderId) use ($test, &$armed): void {
            if (! $armed) {
                return;
            }

            $armed = false;
            $test->tryToWriteTheNumberOnB($orderId);
        };

        $spy = new class($real, $this->log, $bWrites, $afterPlainLoad) implements OrderRepository {
            /** @param list<array{string, string, int}> $log */
            public function __construct(private readonly OrderRepository $real, public array &$log, private readonly Closure $between, private readonly bool $afterPlainLoad) {}

            public function save(Order $order): void
            {
                $this->log[] = ['save', (string) $order->id(), DB::transactionLevel()];
                $this->real->save($order);
            }

            public function findById(string $id): ?Order
            {
                $this->log[] = ['load', $id, DB::transactionLevel()];
                $order = $this->real->findById($id);

                if ($this->afterPlainLoad) {
                    ($this->between)($id);
                }

                return $order;
            }

            public function hasAnyForAccount(string $accountId, ?string $exceptOrderId = null): bool
            {
                return $this->real->hasAnyForAccount($accountId, $exceptOrderId);
            }

            public function findByIdForUpdate(string $id): ?Order
            {
                $order = $this->real->findByIdForUpdate($id);
                $this->log[] = ['locked-load', $id, DB::transactionLevel()];

                if (! $this->afterPlainLoad) {
                    ($this->between)($id);
                }

                return $order;
            }
        };

        $this->log = &$spy->log;
        $this->app->instance(OrderRepository::class, $spy);
    }

    /** Session B, a second connection with a short lock wait: the number goes in and is committed — or is refused by the row lock A holds. */
    public function tryToWriteTheNumberOnB(string $orderId): void
    {
        try {
            $this->committedOnB(function () use ($orderId): void {
                DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
                DB::table('orders')->where('id', $orderId)->update(['tracking_number' => self::NUMBER]);
            });
            $this->bWasBlocked = false;
        } catch (QueryException $e) {
            $this->assertSame(1205, $e->errorInfo[1] ?? null, 'B failed, but not by the lock wait: '.$e->getMessage());
            $this->bWasBlocked = true;
        }
    }

    private function order(OrderStatus $status): string
    {
        $this->actingAsAdministrator();

        return $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: $status, settle: false)['orderId'];
    }

    private function numberOf(string $orderId): ?string
    {
        return DB::table('orders')->where('id', $orderId)->value('tracking_number');
    }

    /** The one rule of a path that saves: every save is preceded by a locked load of the same order, both inside a transaction; B was held off. */
    private function assertLockedThroughout(string $orderId): void
    {
        $saves = array_keys(array_filter($this->log, static fn (array $entry): bool => $entry[0] === 'save'));
        $this->assertNotSame([], $saves, 'the path saved nothing: the test proves nothing');

        foreach ($saves as $position) {
            $save = $this->log[$position];
            $this->assertGreaterThan(0, $save[2], 'a save outside a transaction');

            $locked = array_filter(array_slice($this->log, 0, $position), static fn (array $entry): bool => $entry[0] === 'locked-load' && $entry[1] === $save[1]);
            $this->assertNotSame([], $locked, 'a save of order '.$save[1].' with no locked load of it before');
            $this->assertGreaterThan(0, end($locked)[2], 'the locked load ran outside a transaction: it locks nothing');
        }

        $this->assertTrue($this->bWasBlocked, 'a number written between the load and the save was NOT held off by the load: the path does not lock');
        $this->assertNull($this->numberOf($orderId), 'B was refused, so the number is not there; nothing was written over anything');
    }

    public function test_a_status_change_loads_under_the_lock_and_a_number_written_in_between_waits(): void
    {
        $orderId = $this->order(OrderStatus::PLACED);
        $this->spyOnTheRepository();

        app(OrderStatusChanger::class)->confirm($orderId, $this->at());

        $this->assertSame('confirmed', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertLockedThroughout($orderId);
    }

    public function test_a_cancel_loads_under_the_lock_and_a_number_written_in_between_waits(): void
    {
        $orderId = $this->order(OrderStatus::PLACED);
        $this->spyOnTheRepository();

        app(OrderStatusChanger::class)->cancel($orderId, $this->at());

        $this->assertSame('cancelled', DB::table('orders')->where('id', $orderId)->value('status'));
        $this->assertLockedThroughout($orderId);
    }

    public function test_an_order_edit_loads_under_the_lock_and_a_number_written_in_between_waits(): void
    {
        $orderId = $this->order(OrderStatus::CONFIRMED);
        $this->spyOnTheRepository();

        app(OrderEditor::class)->apply($orderId, 0, [], OrderPromotionCodeChange::unchanged(), null, null, null, new DateTimeImmutable);

        $this->assertSame('1', (string) DB::table('orders')->where('id', $orderId)->value('edit_revision'), 'the edit really happened');
        $this->assertLockedThroughout($orderId);
    }

    public function test_the_tracking_recorder_loads_under_the_lock_and_a_number_written_in_between_waits(): void
    {
        $orderId = $this->order(OrderStatus::CONFIRMED);
        $this->spyOnTheRepository();

        // the recorder's own number goes in AFTER B was refused: B's attempt left nothing behind, and A's write is the one that lands
        $this->assertTrue(app(OrderTrackingRecorder::class)->record($orderId, '9999999999', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable));

        $this->assertTrue($this->bWasBlocked);
        $this->assertSame('9999999999', $this->numberOf($orderId));
        $this->assertSame(['locked-load', 'save'], array_values(array_unique(array_map(static fn (array $entry): string => $entry[0], $this->log))));
    }

    /** The control: why the lock is needed. A plain load, B's number in between, the same save — the number is gone. */
    public function test_without_the_lock_the_same_save_would_wipe_the_number(): void
    {
        $orderId = $this->order(OrderStatus::PLACED);
        $this->spyOnTheRepository(afterPlainLoad: true);

        $repository = app(OrderRepository::class);
        $order = $repository->findById($orderId);   // a plain load: nothing is held, B writes now
        $this->assertFalse($this->bWasBlocked, 'a plain load holds nothing: B gets in');
        $this->assertSame(self::NUMBER, $this->numberOf($orderId));

        $order->confirm();
        $repository->save($order);                  // the aggregate still says «no number»

        $this->assertNull($this->numberOf($orderId), 'the stale aggregate wrote its null over the number: this is what the row lock prevents');
    }
}
