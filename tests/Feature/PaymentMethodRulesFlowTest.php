<?php

namespace Tests\Feature;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Services\Exceptions\NonOfflineRefundAdapterException;
use App\Services\Exceptions\OrderTransitionRefusedException;
use App\Services\Exceptions\PaymentNotSettleableByStaffException;
use App\Services\MoneyOnlyRefunder;
use App\Services\MoneyOnlyRefundRequest;
use App\Services\OrderEditor;
use App\Services\OrderPaymentConfirmer;
use App\Services\OrderPromotionCodeChange;
use App\Services\OrderStatusChanger;
use App\Services\PendingPaymentReissuer;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\Exceptions\OrderNotEditableException;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Enums\RefundChannel;
use EasyCo\Payment\Payment;
use EasyCo\Payment\Tests\CapturedPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\Support\FakeOnlinePayment;
use Tests\Support\ReadsSentNotifications;
use Tests\TestCase;

/**
 * PAY-2: the order rules ask how a method's money arrives. An online method (the test-only fake) and a code nothing registers
 * are held back by the services themselves, not only by hidden buttons.
 */
class PaymentMethodRulesFlowTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use ReadsSentNotifications;
    use RefreshDatabase;

    private const UNKNOWN = 'mystery_pay';

    private FakeOnlinePayment $online;

    protected function setUp(): void
    {
        parent::setUp();

        $this->online = FakeOnlinePayment::install($this->app);
        $this->actAsPanelAdministrator();
    }

    public static function notSettleableByStaff(): array
    {
        return ['online' => [FakeOnlinePayment::CODE], 'unknown code' => [self::UNKNOWN]];
    }

    /** @return array{orderId: string, saleLineIds: list<string>, variationIds: list<string>, payment: Payment} */
    private function orderWith(string $method, OrderStatus $status, bool $captured = false): array
    {
        $order = $this->refundableOrder([['quantity' => 2, 'unit' => 1000]], status: $status, method: $method, settle: false);
        $payment = Payment::create($order['orderId'], $method, $this->eur(2000), PaymentStatus::PENDING);
        $at = new DateTimeImmutable('2026-09-28 09:00:00');
        $captured ? CapturedPayment::capture($payment, 'ref-'.$order['orderId'], $at) : $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, $at);
        app(PaymentRepository::class)->save($payment);
        $order['payment'] = $payment;

        return $order;
    }

    private function changer(): OrderStatusChanger
    {
        return app(OrderStatusChanger::class);
    }

    private function statusOf(string $orderId): string
    {
        return (string) DB::table('orders')->where('id', $orderId)->value('status');
    }

    /** @return array<int, mixed> everything a refusal must leave untouched */
    private function snapshot(string $orderId): array
    {
        return [
            DB::table('orders')->where('id', $orderId)->get()->all(),
            DB::table('payments')->where('order_id', $orderId)->orderBy('id')->get()->all(),
            DB::table('order_events')->where('order_id', $orderId)->count(),
            DB::table('operational_sales_sale_lines')->count(),
            DB::table('payment_refunds')->count(),
            $this->online->charges,
        ];
    }

    /** @param class-string<\Throwable> $class */
    private function assertRefusedAndUntouched(string $orderId, string $class, callable $call): \Throwable
    {
        $before = $this->snapshot($orderId);

        try {
            $call();
            $this->fail("expected {$class}");
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e, $e->getMessage());
        }

        $this->assertEquals($before, $this->snapshot($orderId), 'a refusal writes nothing and charges nothing');

        return $e;
    }

    // ---- not settled -------------------------------------------------------------------------------------------------------

    #[DataProvider('notSettleableByStaff')]
    public function test_an_unpaid_order_is_not_confirmed_shipped_or_marked_as_received(string $method): void
    {
        $placed = $this->orderWith($method, OrderStatus::PLACED);
        $e = $this->assertRefusedAndUntouched($placed['orderId'], OrderTransitionRefusedException::class,
            fn () => $this->changer()->confirm($placed['orderId'], $this->at()));
        $this->assertSame('online_payment_not_received', $e->reason()->value);

        $confirmed = $this->orderWith($method, OrderStatus::CONFIRMED);
        $e = $this->assertRefusedAndUntouched($confirmed['orderId'], OrderTransitionRefusedException::class,
            fn () => $this->changer()->ship($confirmed['orderId'], $this->at()));
        $this->assertSame('online_payment_not_received', $e->reason()->value);
    }

    #[DataProvider('notSettleableByStaff')]
    public function test_the_four_settlement_doors_refuse_it(string $method): void
    {
        $order = $this->orderWith($method, OrderStatus::CONFIRMED);
        $id = (string) $order['payment']->id();
        $confirmer = app(OrderPaymentConfirmer::class);

        foreach ([
            fn () => $confirmer->confirm($id, $this->at()),
            fn () => DB::transaction(fn () => $confirmer->confirmWithinOpenTransaction($id, $this->at())),
            fn () => DB::transaction(fn () => $confirmer->confirmReconciledWithinOpenTransaction($id, $this->at())),
            fn () => DB::transaction(fn () => $confirmer->confirmAcceptedWithinOpenTransaction($id, $this->at(), $this->eur(1500), 'accepted')),
        ] as $door) {
            $this->assertRefusedAndUntouched($order['orderId'], PaymentNotSettleableByStaffException::class, $door);
        }
    }

    #[DataProvider('notSettleableByStaff')]
    public function test_it_cannot_be_edited_or_reissued(string $method): void
    {
        foreach ([false, true] as $captured) {
            $order = $this->orderWith($method, OrderStatus::PLACED, $captured);
            $this->assertRefusedAndUntouched($order['orderId'], OrderNotEditableException::class, fn () => app(OrderEditor::class)->apply(
                $order['orderId'], 0, [], OrderPromotionCodeChange::unchanged(), null, null, null, $this->at(),
            ));
        }

        $order = $this->orderWith($method, OrderStatus::PLACED);
        $this->assertRefusedAndUntouched($order['orderId'], PaymentNotSettleableByStaffException::class,
            fn () => DB::transaction(fn () => app(PendingPaymentReissuer::class)->reissueFor($order['payment'], $this->eur(900), $this->at())));
    }

    #[DataProvider('notSettleableByStaff')]
    public function test_an_unpaid_order_can_be_cancelled_and_the_stock_comes_back(string $method): void
    {
        $order = $this->orderWith($method, OrderStatus::PLACED);
        $stock = $this->stockOf($order['variationIds'][0]);

        $this->changer()->cancel($order['orderId'], $this->at());

        $this->assertSame('cancelled', $this->statusOf($order['orderId']));
        $this->assertSame($stock + 2, $this->stockOf($order['variationIds'][0]));
        $this->assertSame(0, DB::table('payments')->where('order_id', $order['orderId'])->whereNull('voided_at')->count());
        $this->assertSame(0, $this->online->charges);
    }

    #[DataProvider('notSettleableByStaff')]
    public function test_a_shipped_order_still_unpaid_is_delivered_and_stays_unpaid(string $method): void
    {
        $order = $this->orderWith($method, OrderStatus::SHIPPED);

        $this->changer()->deliver($order['orderId'], $this->at());

        $this->assertSame('delivered', $this->statusOf($order['orderId']));
        $this->assertNull(DB::table('payments')->where('order_id', $order['orderId'])->value('confirmed_at'));
    }

    #[DataProvider('notSettleableByStaff')]
    public function test_a_partial_return_of_an_unpaid_order_is_refused_and_rolled_back(string $method): void
    {
        $order = $this->orderWith($method, OrderStatus::SHIPPED);

        $this->assertRefusedAndUntouched($order['orderId'], PaymentNotSettleableByStaffException::class, fn () => $this->changer()->recordReturn(
            $order['orderId'], [['originatingSaleLineId' => $order['saleLineIds'][0], 'quantityReturned' => 1, 'restock' => true]], $this->at(),
        ));
    }

    // ---- paid --------------------------------------------------------------------------------------------------------------

    public function test_a_captured_online_payment_lets_the_order_be_confirmed_and_shipped(): void
    {
        $order = $this->orderWith(FakeOnlinePayment::CODE, OrderStatus::PLACED, captured: true);

        $this->changer()->confirm($order['orderId'], $this->at());
        $this->changer()->ship($order['orderId'], $this->at());
        $this->changer()->deliver($order['orderId'], $this->at());

        $this->assertSame('delivered', $this->statusOf($order['orderId']));
    }

    #[DataProvider('notSettleableByStaff')]
    public function test_refunding_it_is_refused_by_name_and_rolled_back(string $method): void
    {
        $cancel = $this->orderWith($method, OrderStatus::CONFIRMED, captured: true);
        $return = $this->orderWith($method, OrderStatus::SHIPPED, captured: true);

        foreach ([
            [$cancel, fn () => $this->changer()->cancel($cancel['orderId'], $this->at())],
            [$return, fn () => $this->changer()->recordReturn($return['orderId'], [['originatingSaleLineId' => $return['saleLineIds'][0], 'quantityReturned' => 1, 'restock' => true]], $this->at())],
            [$return, fn () => app(MoneyOnlyRefunder::class)->record($return['orderId'], new MoneyOnlyRefundRequest(
                shipping: $this->eur(0), adjustment: $this->eur(100), reason: 'goodwill', channel: RefundChannel::BANK,
            ), $this->at())],
        ] as [$order, $call]) {
            $this->assertRefusedAndUntouched($order['orderId'], NonOfflineRefundAdapterException::class, $call);
        }
    }

    // ---- the order page ----------------------------------------------------------------------------------------------------

    #[DataProvider('notSettleableByStaff')]
    public function test_the_order_page_refuses_in_words_and_offers_no_receipt_or_edit(string $method): void
    {
        $placed = $this->orderWith($method, OrderStatus::PLACED);

        Livewire::test(ViewOrder::class, ['record' => $placed['orderId']])
            ->assertActionVisible('confirm')
            ->assertActionHidden('mark_as_received')
            // the edit button lives in the infolist: a hidden one is not resolvable by name, so the page is asked
            ->assertDontSee('edit_order', escape: false)
            ->callAction('confirm');

        $this->assertSame('placed', $this->statusOf($placed['orderId']));
        $this->assertSame([__('orders.refusal_reasons.online_payment_not_received')], $this->sentNotificationBodies());

        $paid = $this->orderWith($method, OrderStatus::CONFIRMED, captured: true);
        Livewire::test(ViewOrder::class, ['record' => $paid['orderId']])->callAction('cancel');

        $this->assertSame('confirmed', $this->statusOf($paid['orderId']));
        $this->assertNotSame('orders.refunds.online_not_built', __('orders.refunds.online_not_built'));
        $this->assertContains(__('orders.refunds.online_not_built'), $this->sentNotificationBodies());
    }

    /** @return list<string> */
    private function sentNotificationBodies(): array
    {
        return $this->pulledNotifications()->map(fn ($notification): string => (string) $notification->getBody())->values()->all();
    }
}
