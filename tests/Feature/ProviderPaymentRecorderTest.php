<?php

namespace Tests\Feature;

use App\Enums\OrderRefusalReason;
use App\Enums\ProviderPaymentOutcome;
use App\Filament\Resources\OrderResource;
use App\Filament\StaffPanelUser;
use App\Hooks\HookEventContext;
use App\Orders\AmountDue;
use App\Orders\OrderPayments;
use App\Services\Exceptions\NonOfflineRefundAdapterException;
use App\Services\OrderStatusChanger;
use App\Services\ProviderPaymentFact;
use App\Services\ProviderPaymentRecorder;
use App\Shipments\CollectOnDelivery;
use DateTimeImmutable;
use EasyCo\Extensibility\Hook;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Contracts\PaymentSessionRepository;
use EasyCo\Payment\Enums\PaymentMode;
use EasyCo\Payment\Enums\PaymentSessionStatus;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Enums\PaymentUnmatchedReason;
use EasyCo\Payment\Payment;
use EasyCo\Payment\PaymentSession;
use EasyCo\Pricing\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\OpensPaymentSessions;
use Tests\Support\FakeOnlinePayment;
use Tests\TestCase;

/** PAY-3: App\Services\ProviderPaymentRecorder, the one door for «paid through a provider». Proven with a method that exists only in tests. */
class ProviderPaymentRecorderTest extends TestCase
{
    use BuildsRefundableOrders;
    use OpensPaymentSessions;
    use RefreshDatabase;

    /** @var list<array{Payment, HookEventContext, int}> */
    private array $captures = [];

    protected function setUp(): void
    {
        parent::setUp();

        FakeOnlinePayment::install($this->app);
        $model = StaffPanelUser::find($this->actingAsAdministrator()->id);
        $this->actingAs($model, 'staff');
        session()->forget('password_hash_staff');
        Hook::action('order.payment_captured', function (Payment $payment, HookEventContext $context): void {
            $this->captures[] = [$payment, $context, DB::transactionLevel()];
        });
    }

    private function record(ProviderPaymentFact $fact): ProviderPaymentOutcome
    {
        return app(ProviderPaymentRecorder::class)->record($fact);
    }

    /** @return array<string, list<array<string, mixed>>> every row this door could touch */
    private function snapshot(): array
    {
        $out = [];

        foreach (['orders', 'payments', 'payment_sessions', 'order_events', 'stock_levels'] as $table) {
            $out[$table] = DB::table($table)->orderBy($table === 'stock_levels' ? 'variation_id' : 'id')->get()->map(static fn (object $row): array => (array) $row)->all();
        }

        return $out;
    }

    private function assertNothingWritten(ProviderPaymentOutcome $expected, ProviderPaymentFact $fact, string $case = ''): void
    {
        $before = $this->snapshot();
        $captures = count($this->captures);

        $this->assertSame($expected, $this->record($fact), $case);
        $this->assertSame($before, $this->snapshot(), $case);
        $this->assertCount($captures, $this->captures, $case);
    }

    private function assertUnmatched(PaymentUnmatchedReason $reason, array $order, ?ProviderPaymentFact $fact = null): void
    {
        $fact ??= $order['fact'];
        $before = $this->snapshot();

        $this->assertSame(ProviderPaymentOutcome::UNMATCHED, $this->record($fact));

        $after = $this->snapshot();
        $this->assertSame($before['orders'], $after['orders'], 'the order is as it was');
        $this->assertSame($before['payments'], $after['payments'], 'the payment is as it was');
        $this->assertSame($before['stock_levels'], $after['stock_levels']);

        $session = app(PaymentSessionRepository::class)->findByPublicId($fact->publicId);
        $this->assertSame(PaymentSessionStatus::PAID, $session->status());
        $this->assertSame($reason, $session->unmatchedReason());
        $this->assertTrue($session->paidAmount()->equals($fact->amount));
        $this->assertSame($fact->providerPaymentReference, $session->providerPaymentReference());

        $new = array_slice($after['order_events'], count($before['order_events']));
        $this->assertCount(1, $new);
        $this->assertSame(['payment_unmatched', $reason->value, (int) $session->paymentId(), null, null], [$new[0]['type'], $new[0]['reason'], (int) $new[0]['payment_id'], $new[0]['from_status'], $new[0]['to_status']]);
        $this->assertSame([], $this->captures, 'no hook says «captured»');
    }

    // ---- captured --------------------------------------------------------------------------------------------------------------

    public function test_matching_money_settles_the_payment_and_nothing_else_about_the_order(): void
    {
        $order = $this->onlineOrderWithSession();
        $before = $this->snapshot();

        $this->assertSame(ProviderPaymentOutcome::CAPTURED, $this->record($order['fact']));

        $payment = app(PaymentRepository::class)->findById((string) $order['payment']->id());
        $this->assertSame(PaymentStatus::CAPTURED, $payment->status());
        $this->assertSame($order['fact']->providerPaymentReference, $payment->providerReference());
        $this->assertSame(PaymentMode::TEST, $payment->providerMode());
        $this->assertEquals($order['fact']->capturedAt, $payment->capturedAt());
        $this->assertEquals($payment->capturedAt(), $payment->settledAt());
        $this->assertNull($payment->confirmedAt());

        $session = app(PaymentSessionRepository::class)->findByPublicId($order['fact']->publicId);
        $this->assertSame(PaymentSessionStatus::PAID, $session->status());
        $this->assertNull($session->unmatchedReason());
        $this->assertSame(2000, $session->paidAmount()->minorValue());

        $after = $this->snapshot();
        $this->assertSame($before['orders'], $after['orders'], 'capturing never moves the order');
        $this->assertSame($before['stock_levels'], $after['stock_levels']);

        $event = DB::table('order_events')->where('order_id', $order['orderId'])->sole();
        $this->assertSame(['payment_captured', null, (int) $payment->id(), null, null], [$event->type, $event->reason, (int) $event->payment_id, $event->from_status, $event->to_status]);
        $this->assertSame('2026-09-28 09:20:00', $event->occurred_at);

        $this->assertCount(1, $this->captures);
        [$heard, $context] = $this->captures[0];
        $this->assertSame($payment->id(), $heard->id());
        $this->assertTrue($heard->isSettled());
        $this->assertSame('oe:'.$event->id, $context->eventKey);
    }

    public function test_after_a_capture_every_reader_says_paid(): void
    {
        $order = $this->onlineOrderWithSession();
        $changer = app(OrderStatusChanger::class);
        $this->assertSame(OrderRefusalReason::ONLINE_PAYMENT_NOT_RECEIVED, $changer->shippingPaymentRefusal($order['orderId']));

        $this->record($order['fact']);

        $payments = app(PaymentRepository::class)->findByOrderId($order['orderId']);
        $this->assertSame($order['payment']->id(), OrderPayments::settled($payments)?->id());
        $this->assertNull(AmountDue::of(OrderStatus::PLACED, OrderPayments::current($payments)));
        $this->assertTrue($changer->paymentAllowsShipping($order['orderId']));
        $this->assertNull(app(CollectOnDelivery::class)->minor($order['orderId']), 'the waybill collects nothing');

        $this->get(OrderResource::getUrl('view', ['record' => $order['orderId']]))->assertOk()
            ->assertSee(__('orders.payment_settled_yes'))
            ->assertSee(__('orders.fields.payment_confirmed_at'))
            ->assertSee(\App\Filament\Support\OrderPageDate::dateTime($order['fact']->capturedAt))
            ->assertSee(__('orders.event_type_options.payment_captured'));
    }

    public function test_an_attempt_that_was_never_answered_is_captured_too(): void
    {
        $order = $this->onlineOrderWithSession(answered: false);

        $this->assertSame(ProviderPaymentOutcome::CAPTURED, $this->record($order['fact']));

        $payment = app(PaymentRepository::class)->findById((string) $order['payment']->id());
        $this->assertEquals($order['fact']->capturedAt, $payment->attemptedAt());
    }

    /** @return array<string, array{bool, bool}> */
    public static function lateSessions(): array
    {
        return ['the provider answer never reached us' => [false, false], 'expired' => [true, true], 'expired before the provider answered' => [false, true]];
    }

    #[DataProvider('lateSessions')]
    public function test_money_wins_over_a_session_that_is_not_open(bool $open, bool $expired): void
    {
        $order = $this->onlineOrderWithSession();
        $first = $order['session'];
        $first->markExpired();
        app(PaymentSessionRepository::class)->save($first);
        $session = $this->sessionFor($order['payment'], $open);
        $expired && $session->markExpired();
        app(PaymentSessionRepository::class)->save($session);

        $this->assertSame(ProviderPaymentOutcome::CAPTURED, $this->record($this->factFor($session)));
        $this->assertSame('cs_'.$session->publicId(), app(PaymentSessionRepository::class)->findByPublicId($session->publicId())->providerSessionReference());
    }

    public function test_the_same_fact_twice_is_one_capture_one_event_one_hook(): void
    {
        $order = $this->onlineOrderWithSession();
        $this->record($order['fact']);

        $this->assertNothingWritten(ProviderPaymentOutcome::ALREADY_RECORDED, $order['fact']);

        $this->assertCount(1, $this->captures);
        $this->assertSame(1, DB::table('order_events')->where('type', 'payment_captured')->count());
    }

    public function test_the_hook_fires_after_the_commit_and_a_throwing_listener_undoes_nothing(): void
    {
        $order = $this->onlineOrderWithSession();
        $level = DB::transactionLevel();
        Hook::action('order.payment_captured', static fn () => throw new RuntimeException('a broken listener'));

        $outcome = $this->record($order['fact']);

        $this->assertSame(ProviderPaymentOutcome::CAPTURED, $outcome);
        $this->assertSame($level, $this->captures[0][2], 'no transaction of ours was open when the listener ran');
        $this->assertSame('captured', DB::table('payments')->where('id', $order['payment']->id())->value('status'));
    }

    // ---- unknown ---------------------------------------------------------------------------------------------------------------

    public function test_what_is_not_ours_writes_nothing(): void
    {
        $order = $this->onlineOrderWithSession();
        $session = $order['session'];

        foreach ([
            'no such session' => $this->factFor($session, publicId: '01JGC0T6M3Q8S1V5X7Z9ABCDEF'),
            'another mode' => $this->factFor($session, mode: PaymentMode::LIVE),
            'another method of ours' => $this->factFor($session, method: 'bank_transfer'),
            'a method nothing describes' => $this->factFor($session, method: 'mystery_pay'),
            'another provider session' => $this->factFor($session, sessionReference: 'cs_other'),
        ] as $case => $fact) {
            $this->assertNothingWritten(ProviderPaymentOutcome::UNKNOWN, $fact, $case);
        }
    }

    public function test_a_session_of_a_method_staff_settle_or_nothing_describes_is_unknown(): void
    {
        foreach (['cash_on_delivery', 'bank_transfer', 'mystery_pay'] as $method) {
            $order = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: OrderStatus::PLACED, method: $method, settle: false);
            $payment = Payment::create($order['orderId'], $method, $this->eur(1000), PaymentStatus::PENDING);
            app(PaymentRepository::class)->save($payment);

            $this->assertNothingWritten(ProviderPaymentOutcome::UNKNOWN, $this->factFor($this->sessionFor($payment)), $method);
        }
    }

    // ---- conflict --------------------------------------------------------------------------------------------------------------

    public function test_other_money_for_a_paid_session_is_a_conflict_logged_with_ids_only(): void
    {
        $order = $this->onlineOrderWithSession();
        $this->record($order['fact']);
        Log::spy();

        $this->assertNothingWritten(ProviderPaymentOutcome::CONFLICT, $this->factFor($order['session'], paymentReference: 'pi_second'));

        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'payments.provider_payment_conflict'
            && $context === ['order_id' => $order['orderId'], 'payment_id' => $order['payment']->id(), 'payment_session_id' => $order['session']->id()]);
    }

    /** The unique key on the reference, not a check of ours, stops one provider payment from settling two orders. */
    public function test_a_provider_payment_that_already_settled_another_order_is_a_conflict_and_not_an_exception(): void
    {
        $first = $this->onlineOrderWithSession();
        $second = $this->onlineOrderWithSession();
        $this->record($first['fact']);
        Log::spy();

        $this->assertNothingWritten(ProviderPaymentOutcome::CONFLICT, $this->factFor($second['session'], paymentReference: $first['fact']->providerPaymentReference));
        Log::shouldHaveReceived('error')->once();
    }

    // ---- unmatched -------------------------------------------------------------------------------------------------------------

    #[DataProvider('closedStatuses')]
    public function test_money_for_a_closed_order_is_kept_and_not_applied(OrderStatus $status): void
    {
        $this->assertUnmatched(PaymentUnmatchedReason::ORDER_CLOSED, $this->onlineOrderWithSession($status));
    }

    public static function closedStatuses(): array
    {
        return ['cancelled' => [OrderStatus::CANCELLED], 'refunded' => [OrderStatus::REFUNDED]];
    }

    public function test_money_for_an_order_another_payment_settled_is_kept_and_not_applied(): void
    {
        $order = $this->onlineOrderWithSession();
        $other = Payment::create($order['orderId'], 'bank_transfer', $this->eur(2000), PaymentStatus::PENDING);
        $other->recordAttemptResult(PaymentStatus::PENDING, null, null, $this->at());
        $other->confirm($this->at());
        app(PaymentRepository::class)->save($other);

        $this->assertUnmatched(PaymentUnmatchedReason::ALREADY_PAID, $order);
    }

    /** The customer paid the same payment twice: through an old page and through a new one. */
    public function test_a_second_session_of_a_captured_payment_is_already_paid(): void
    {
        $order = $this->onlineOrderWithSession();
        $order['session']->markExpired();
        app(PaymentSessionRepository::class)->save($order['session']);
        $second = $this->sessionFor($order['payment']);
        $this->record($this->factFor($second));
        $this->captures = [];

        $this->assertUnmatched(PaymentUnmatchedReason::ALREADY_PAID, $order);
    }

    #[DataProvider('closedPayments')]
    public function test_money_for_a_payment_that_is_not_open_is_kept_and_not_applied(string $state): void
    {
        $order = $this->onlineOrderWithSession(answered: false);
        $payment = $order['payment'];
        $payment->recordAttemptResult($state === 'failed' ? PaymentStatus::FAILED : PaymentStatus::PENDING, null, null, $this->at());
        $state === 'voided' && $payment->void($this->at());
        app(PaymentRepository::class)->save($payment);

        $this->assertUnmatched(PaymentUnmatchedReason::PAYMENT_NOT_OPEN, $order);
    }

    public static function closedPayments(): array
    {
        return ['voided' => ['voided'], 'failed' => ['failed']];
    }

    #[DataProvider('otherAmounts')]
    public function test_another_amount_or_currency_is_kept_and_not_applied(int $minor, string $currency): void
    {
        $order = $this->onlineOrderWithSession();

        $this->assertUnmatched(PaymentUnmatchedReason::AMOUNT_MISMATCH, $order, $this->factFor($order['session'], amount: Money::fromMinorUnits($minor, $currency)));
    }

    public static function otherAmounts(): array
    {
        return ['less' => [1999, 'EUR'], 'more' => [2001, 'EUR'], 'another currency' => [2000, 'USD']];
    }

    /** closed order > already paid > payment not open > amount: each case also holds every later one. */
    public function test_the_first_reason_that_applies_is_the_one_recorded(): void
    {
        $wrong = Money::fromMinorUnits(1, 'EUR');

        foreach ([
            [PaymentUnmatchedReason::ORDER_CLOSED, OrderStatus::CANCELLED, true],
            [PaymentUnmatchedReason::ALREADY_PAID, OrderStatus::PLACED, true],
            [PaymentUnmatchedReason::PAYMENT_NOT_OPEN, OrderStatus::PLACED, false],
        ] as [$reason, $status, $alsoPaid]) {
            $order = $this->onlineOrderWithSession($status);
            $order['payment']->void($this->at());
            app(PaymentRepository::class)->save($order['payment']);

            if ($alsoPaid) {
                $other = Payment::create($order['orderId'], 'bank_transfer', $this->eur(2000), PaymentStatus::PENDING);
                $other->recordAttemptResult(PaymentStatus::PENDING, null, null, $this->at());
                $other->confirm($this->at());
                app(PaymentRepository::class)->save($other);
            }

            $this->assertUnmatched($reason, $order, $this->factFor($order['session'], amount: $wrong));
        }
    }

    public function test_the_same_unmatched_money_again_writes_nothing(): void
    {
        $order = $this->onlineOrderWithSession(OrderStatus::CANCELLED);
        $this->record($order['fact']);

        $this->assertNothingWritten(ProviderPaymentOutcome::ALREADY_RECORDED, $order['fact']);
    }

    public function test_staff_read_a_sentence_for_every_reason_and_never_the_code(): void
    {
        foreach (PaymentUnmatchedReason::cases() as $reason) {
            foreach (['bg', 'en'] as $locale) {
                $this->assertTrue(Lang::has('orders.payment_unmatched_reasons.'.$reason->value, $locale, false), "{$locale}: {$reason->value}");
            }
        }

        $order = $this->onlineOrderWithSession(OrderStatus::CANCELLED);
        $this->record($order['fact']);

        $this->get(OrderResource::getUrl('view', ['record' => $order['orderId']]))->assertOk()
            ->assertSee(__('orders.event_type_options.payment_unmatched'))
            ->assertSee(__('orders.payment_unmatched_reasons.order_closed'))
            ->assertDontSee('order_closed');
    }

    // ---- with the other doors -------------------------------------------------------------------------------------------------

    public function test_a_capture_after_a_cancel_and_a_cancel_after_a_capture(): void
    {
        $changer = app(OrderStatusChanger::class);

        $cancelled = $this->onlineOrderWithSession();
        $changer->cancel($cancelled['orderId'], $this->at());
        $this->assertUnmatched(PaymentUnmatchedReason::ORDER_CLOSED, $cancelled);

        $captured = $this->onlineOrderWithSession();
        $this->record($captured['fact']);

        try {
            $changer->cancel($captured['orderId'], $this->at());
            $this->fail('an online refund does not exist yet.');
        } catch (NonOfflineRefundAdapterException) {
            $this->assertSame('placed', DB::table('orders')->where('id', $captured['orderId'])->value('status'));
        }
    }

    public function test_a_fact_with_a_blank_reference_or_no_money_cannot_be_made(): void
    {
        $session = $this->onlineOrderWithSession()['session'];

        foreach ([
            fn () => $this->factFor($session, paymentReference: ' '),
            fn () => $this->factFor($session, sessionReference: str_repeat('x', 256)),
            fn () => $this->factFor($session, amount: $this->eur(0)),
        ] as $make) {
            try {
                $make();
                $this->fail('such a fact must be refused.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- the repository -------------------------------------------------------------------------------------------------------

    public function test_a_session_round_trips_and_the_live_one_is_found(): void
    {
        $sessions = app(PaymentSessionRepository::class);
        $order = $this->onlineOrderWithSession();
        $session = $order['session'];

        $this->assertEquals($session, $sessions->findByPublicId($session->publicId()));
        $this->assertSame($session->id(), $sessions->findLiveForPayment((string) $order['payment']->id())?->id());

        $this->record($order['fact']);
        $paid = $sessions->findByPublicId($session->publicId());
        $this->assertInstanceOf(PaymentSession::class, $paid);
        $this->assertEquals($order['fact']->capturedAt, $paid->paidAt());
        $this->assertNull($sessions->findLiveForPayment((string) $order['payment']->id()));
        $this->assertNull($sessions->findByPublicId('01JGC0T6M3Q8S1V5X7Z9ABCDEF'));
        $this->assertEquals(new DateTimeImmutable('2026-09-28 10:00:00'), $paid->expiresAt());
    }
}
