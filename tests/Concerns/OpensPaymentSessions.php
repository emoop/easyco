<?php

namespace Tests\Concerns;

use App\Services\ProviderPaymentFact;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Contracts\PaymentSessionRepository;
use EasyCo\Payment\Enums\PaymentMode;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Payment\PaymentSession;
use EasyCo\Pricing\Money;
use Illuminate\Support\Str;
use Tests\Support\FakeOnlinePayment;

/** PAY-3: a real order paid by the test-only online method, its open payment page, and the fact a provider would report. Needs BuildsRefundableOrders. */
trait OpensPaymentSessions
{
    /** @return array{orderId: string, saleLineIds: list<string>, variationIds: list<string>, payment: Payment, session: PaymentSession, fact: ProviderPaymentFact} */
    private function onlineOrderWithSession(OrderStatus $status = OrderStatus::PLACED, bool $answered = true): array
    {
        $order = $this->refundableOrder([['quantity' => 2, 'unit' => 1000]], status: $status, method: FakeOnlinePayment::CODE, settle: false);
        $payment = Payment::create($order['orderId'], FakeOnlinePayment::CODE, $this->eur(2000), PaymentStatus::PENDING);
        $answered && $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));
        app(PaymentRepository::class)->save($payment);
        $session = $this->sessionFor($payment);

        return ['payment' => $payment, 'session' => $session, 'fact' => $this->factFor($session)] + $order;
    }

    private function sessionFor(Payment $payment, bool $open = true, PaymentMode $mode = PaymentMode::TEST): PaymentSession
    {
        $session = PaymentSession::begin((string) Str::ulid(), (string) $payment->id(), $payment->orderId(), $payment->method(), $mode, $payment->amount(), new DateTimeImmutable('2026-09-28 09:00:00'));
        $open && $session->markOpen('cs_'.$session->publicId(), new DateTimeImmutable('2026-09-28 10:00:00'));
        app(PaymentSessionRepository::class)->save($session);

        return $session;
    }

    private function factFor(PaymentSession $session, ?string $paymentReference = null, ?Money $amount = null, ?string $sessionReference = null, ?PaymentMode $mode = null, ?string $method = null, ?string $publicId = null): ProviderPaymentFact
    {
        return new ProviderPaymentFact(
            publicId: $publicId ?? $session->publicId(),
            providerSessionReference: $sessionReference ?? 'cs_'.$session->publicId(),
            providerPaymentReference: $paymentReference ?? 'pi_'.$session->publicId(),
            method: $method ?? $session->method(),
            mode: $mode ?? $session->mode(),
            amount: $amount ?? $session->amount(),
            capturedAt: new DateTimeImmutable('2026-09-28 09:20:00'),
        );
    }
}
