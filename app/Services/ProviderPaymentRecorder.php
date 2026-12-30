<?php

namespace App\Services;

use App\Enums\OrderEventType;
use App\Enums\ProviderPaymentOutcome;
use App\Hooks\AfterCommit;
use App\Hooks\HookEventContext;
use App\Orders\PaymentMethodRules;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Contracts\PaymentSessionRepository;
use EasyCo\Payment\Enums\PaymentSessionStatus;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Enums\PaymentUnmatchedReason;
use EasyCo\Payment\Payment;
use EasyCo\Payment\PaymentSession;
use EasyCo\Payment\Registry\PaymentMethodRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * THE ONE DOOR for «paid through a provider» (PAY-3, payment-domain-design.md §9): the only caller of Payment::capture() and of
 * PaymentSession::markPaid(). Staff's half, «the money was seen to arrive», is OrderPaymentConfirmer, the only writer of confirmed_at.
 *
 * WHAT IT TAKES: a ProviderPaymentFact, which only the provider's answer to OUR question can make. A webhook body is never enough.
 *
 * WHAT IT PROMISES: money that came in is never lost and never counted twice. It either settles the payment (CAPTURED), or it is
 * kept on its session with the reason it did not (UNMATCHED). The order's status never changes here: a captured payment neither
 * confirms nor ships an order.
 *
 * IT DOES NOT THROW for a business case; the outcome says what happened, so a caller can answer the provider. A broken database
 * still throws: the caller must then let the provider ask again.
 */
final class ProviderPaymentRecorder
{
    public function __construct(
        private readonly PaymentSessionRepository $sessions,
        private readonly PaymentRepository $payments,
        private readonly OrderRepository $orders,
        private readonly OrderEventRecorder $events,
        private readonly PaymentMethodRules $methodRules,
        private readonly PaymentMethodRegistry $registry,
    ) {}

    public function record(ProviderPaymentFact $fact): ProviderPaymentOutcome
    {
        if ($this->registry->find($fact->method) === null || ! $this->methodRules->settledByProviderOnly($fact->method)) {
            return ProviderPaymentOutcome::UNKNOWN;
        }

        // Outside the transaction, only to learn which order to lock (OrderPaymentConfirmer::confirm() says why).
        $session = $this->sessions->findByPublicId($fact->publicId);

        if ($session === null || ! self::isAbout($session, $fact)) {
            return ProviderPaymentOutcome::UNKNOWN;
        }

        try {
            return DB::transaction(fn (): ProviderPaymentOutcome => $this->recordUnderLock($fact, $session->orderId()));
        } catch (QueryException $e) {
            if (! self::isDuplicateKey($e)) {
                throw $e;
            }

            // Somebody else's row was first (the keys on the references, on the settled payment). What the database holds now decides.
            $now = $this->sessions->findByPublicId($fact->publicId);

            return $now?->status() === PaymentSessionStatus::PAID ? $this->alreadyPaid($now, $fact) : $this->conflict($now ?? $session);
        }
    }

    private function recordUnderLock(ProviderPaymentFact $fact, string $orderId): ProviderPaymentOutcome
    {
        // THE ORDER LOCK IS THE FIRST STATEMENT (SEC-5b, LockIsFirstStatementTest), then the session, then the payments: every read
        // that decides comes after the lock was granted.
        $order = $this->orders->findByIdForUpdate($orderId);
        $session = $this->sessions->findByPublicIdForUpdate($fact->publicId);

        // The session may have learned its provider reference since the first read.
        if ($order === null || $session === null || ! self::isAbout($session, $fact)) {
            return ProviderPaymentOutcome::UNKNOWN;
        }

        if ($session->status() === PaymentSessionStatus::PAID) {
            return $this->alreadyPaid($session, $fact);
        }

        $payments = $this->payments->findByOrderId($orderId);
        $payment = self::paymentOf($session, $payments);

        if ($payment === null) {
            return ProviderPaymentOutcome::UNKNOWN;
        }

        $reason = self::unmatchedReason($order->status(), $payment, $payments, $fact);

        if ($reason === null) {
            $payment->capture($fact->providerPaymentReference, $fact->mode, $fact->capturedAt);
            $this->payments->save($payment);
        }

        $session->markPaid($fact->providerSessionReference, $fact->providerPaymentReference, $fact->amount, $fact->capturedAt, $reason);
        $this->sessions->save($session);

        $event = $this->events->record(
            orderId: $orderId,
            type: $reason === null ? OrderEventType::PAYMENT_CAPTURED : OrderEventType::PAYMENT_UNMATCHED,
            fromStatus: null,
            toStatus: null,
            reason: $reason?->value,
            transactionId: null,
            occurredAt: $fact->capturedAt,
            paymentId: $payment->id(),
        );

        if ($reason !== null) {
            return ProviderPaymentOutcome::UNMATCHED;
        }

        // Registered here, fired only after the commit; a listener that throws undoes nothing.
        AfterCommit::fire('order.payment_captured', $payment, HookEventContext::fromEvent($event));

        return ProviderPaymentOutcome::CAPTURED;
    }

    /**
     * Why this money does not settle its payment, or null when it does. The ORDER of the questions is the rule: the first one that
     * applies is what staff read.
     *
     * @param  list<Payment>  $payments  every payment of the order
     */
    private static function unmatchedReason(OrderStatus $status, Payment $payment, array $payments, ProviderPaymentFact $fact): ?PaymentUnmatchedReason
    {
        if ($status === OrderStatus::CANCELLED || $status === OrderStatus::REFUNDED) {
            return PaymentUnmatchedReason::ORDER_CLOSED;
        }

        // Any settled payment, this one included: a second session of the same payment can be paid as well.
        foreach ($payments as $other) {
            if ($other->isSettled()) {
                return PaymentUnmatchedReason::ALREADY_PAID;
            }
        }

        if ($payment->isVoided() || $payment->status() === PaymentStatus::FAILED) {
            return PaymentUnmatchedReason::PAYMENT_NOT_OPEN;
        }

        $sameMoney = $fact->amount->currency()->equals($payment->amount()->currency())
            && $fact->amount->minorValue() === $payment->amount()->minorValue();

        return $sameMoney ? null : PaymentUnmatchedReason::AMOUNT_MISMATCH;
    }

    /** The same method, mode and provider session. A session whose provider answer never reached us has no reference to compare yet. */
    private static function isAbout(PaymentSession $session, ProviderPaymentFact $fact): bool
    {
        return $session->method() === $fact->method
            && $session->mode() === $fact->mode
            && ($session->providerSessionReference() === null || $session->providerSessionReference() === $fact->providerSessionReference);
    }

    /** @param list<Payment> $payments */
    private static function paymentOf(PaymentSession $session, array $payments): ?Payment
    {
        foreach ($payments as $payment) {
            if ($payment->id() === $session->paymentId()) {
                return $payment;
            }
        }

        return null;
    }

    private function alreadyPaid(PaymentSession $session, ProviderPaymentFact $fact): ProviderPaymentOutcome
    {
        return $session->providerPaymentReference() === $fact->providerPaymentReference
            ? ProviderPaymentOutcome::ALREADY_RECORDED
            : $this->conflict($session);
    }

    private function conflict(PaymentSession $session): ProviderPaymentOutcome
    {
        Log::error('payments.provider_payment_conflict', [
            'order_id' => $session->orderId(),
            'payment_id' => $session->paymentId(),
            'payment_session_id' => $session->id(),
        ]);

        return ProviderPaymentOutcome::CONFLICT;
    }

    /** SQLSTATE 23000 + the driver's duplicate-key code (MySQL 1062, SQLite 19) — never the message (CLAUDE.md rule 3). */
    private static function isDuplicateKey(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '23000' && in_array((int) ($exception->errorInfo[1] ?? 0), [1062, 19], true);
    }
}
