<?php

namespace EasyCo\Payment;

use DateTimeImmutable;
use EasyCo\Payment\Enums\PaymentMode;
use EasyCo\Payment\Enums\PaymentSessionStatus;
use EasyCo\Payment\Enums\PaymentUnmatchedReason;
use EasyCo\Pricing\Money;
use InvalidArgumentException;
use LogicException;

/**
 * ONE hosted payment page opened at a provider for ONE payment (PAY-3, payment-domain-design.md §9). A payment can have several
 * over time (one expired, a new one opened), at most one of them live.
 *
 * THE ROW EXISTS BEFORE THE PROVIDER IS CALLED (CREATING), so publicId - ours, a ULID - can be both what the provider sends back
 * and the idempotency key of the call.
 *
 * PAID IS A FACT ABOUT MONEY, not about the payment: it holds what was really paid. When that money did not settle the payment,
 * unmatchedReason says why. Money wins over an expiry; a PAID session never changes again.
 *
 * It holds no personal data.
 */
final class PaymentSession
{
    private const PUBLIC_ID = '/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D';

    private function __construct(
        private ?string $id,
        private readonly string $publicId,
        private readonly string $paymentId,
        private readonly string $orderId,
        private readonly string $method,
        private readonly PaymentMode $mode,
        private readonly Money $amount,
        private readonly DateTimeImmutable $createdAt,
        private PaymentSessionStatus $status,
        private ?string $providerSessionReference = null,
        private ?DateTimeImmutable $expiresAt = null,
        private ?DateTimeImmutable $paidAt = null,
        private ?string $providerPaymentReference = null,
        private ?Money $paidAmount = null,
        private ?PaymentUnmatchedReason $unmatchedReason = null,
    ) {
        if (preg_match(self::PUBLIC_ID, $publicId) !== 1) {
            throw new InvalidArgumentException('PaymentSession: the public id must be a ULID in upper case.');
        }

        foreach (['paymentId' => $paymentId, 'orderId' => $orderId, 'method' => $method] as $name => $value) {
            if (trim($value) === '') {
                throw new InvalidArgumentException("PaymentSession {$name} must not be empty.");
            }
        }

        if (! $amount->isPositive()) {
            throw new InvalidArgumentException('PaymentSession: the amount must be positive.');
        }
    }

    /** A new session, before the provider is asked for anything. $publicId is a new ULID the caller made. */
    public static function begin(string $publicId, string $paymentId, string $orderId, string $method, PaymentMode $mode, Money $amount, DateTimeImmutable $createdAt): self
    {
        return new self(null, $publicId, $paymentId, $orderId, $method, $mode, $amount, $createdAt, PaymentSessionStatus::CREATING);
    }

    /** PERSISTENCE-LAYER ONLY, like Payment::reconstituteFromStorage(). */
    public static function reconstituteFromStorage(
        string $id,
        string $publicId,
        string $paymentId,
        string $orderId,
        string $method,
        PaymentMode $mode,
        Money $amount,
        DateTimeImmutable $createdAt,
        PaymentSessionStatus $status,
        ?string $providerSessionReference,
        ?DateTimeImmutable $expiresAt,
        ?DateTimeImmutable $paidAt,
        ?string $providerPaymentReference,
        ?Money $paidAmount,
        ?PaymentUnmatchedReason $unmatchedReason,
    ): self {
        return new self(
            $id, $publicId, $paymentId, $orderId, $method, $mode, $amount, $createdAt, $status,
            $providerSessionReference, $expiresAt, $paidAt, $providerPaymentReference, $paidAmount, $unmatchedReason,
        );
    }

    /** CREATING -> OPEN: the provider answered. */
    public function markOpen(string $providerSessionReference, DateTimeImmutable $expiresAt): void
    {
        if ($this->status !== PaymentSessionStatus::CREATING) {
            throw $this->refused('opened');
        }

        self::assertReference('session', $providerSessionReference);

        $this->status = PaymentSessionStatus::OPEN;
        $this->providerSessionReference = $providerSessionReference;
        $this->expiresAt = $expiresAt;
    }

    /** CREATING | OPEN -> EXPIRED: nobody can pay through it any more. Money that came in anyway is still recorded (markPaid()). */
    public function markExpired(): void
    {
        if (! $this->isLive()) {
            throw $this->refused('expired');
        }

        $this->status = PaymentSessionStatus::EXPIRED;
    }

    /**
     * CREATING | OPEN | EXPIRED -> PAID: what was really paid through it, and why it did not settle the payment (null = it did).
     * A session whose provider answer never reached us learns its reference here; a known one never changes.
     */
    public function markPaid(string $providerSessionReference, string $providerPaymentReference, Money $paidAmount, DateTimeImmutable $paidAt, ?PaymentUnmatchedReason $unmatchedReason = null): void
    {
        if ($this->status === PaymentSessionStatus::PAID) {
            throw $this->refused('paid');
        }

        self::assertReference('session', $providerSessionReference);
        self::assertReference('payment', $providerPaymentReference);

        if ($this->providerSessionReference !== null && $this->providerSessionReference !== $providerSessionReference) {
            throw new LogicException("PaymentSession: another provider session's money cannot be recorded here.");
        }

        if (! $paidAmount->isPositive()) {
            throw new InvalidArgumentException('PaymentSession: the paid amount must be positive.');
        }

        $this->status = PaymentSessionStatus::PAID;
        $this->providerSessionReference = $providerSessionReference;
        $this->providerPaymentReference = $providerPaymentReference;
        $this->paidAmount = $paidAmount;
        $this->paidAt = $paidAt;
        $this->unmatchedReason = $unmatchedReason;
    }

    public function assignId(string $id): void
    {
        if ($this->id !== null) {
            throw new LogicException('PaymentSession already has an id; assignId() is a one-time operation.');
        }

        $this->id = $id;
    }

    public function id(): ?string
    {
        return $this->id;
    }

    public function publicId(): string
    {
        return $this->publicId;
    }

    public function paymentId(): string
    {
        return $this->paymentId;
    }

    public function orderId(): string
    {
        return $this->orderId;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function mode(): PaymentMode
    {
        return $this->mode;
    }

    /** What the customer was asked to pay on this page. */
    public function amount(): Money
    {
        return $this->amount;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function status(): PaymentSessionStatus
    {
        return $this->status;
    }

    /** CREATING or OPEN: the customer may still pay through it. At most one per payment. */
    public function isLive(): bool
    {
        return $this->status === PaymentSessionStatus::CREATING || $this->status === PaymentSessionStatus::OPEN;
    }

    public function providerSessionReference(): ?string
    {
        return $this->providerSessionReference;
    }

    public function expiresAt(): ?DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function paidAt(): ?DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function providerPaymentReference(): ?string
    {
        return $this->providerPaymentReference;
    }

    public function paidAmount(): ?Money
    {
        return $this->paidAmount;
    }

    /** Null on a PAID session = the money settled the payment. */
    public function unmatchedReason(): ?PaymentUnmatchedReason
    {
        return $this->unmatchedReason;
    }

    private static function assertReference(string $which, string $reference): void
    {
        if (trim($reference) === '' || mb_strlen($reference) > Payment::MAX_PROVIDER_REFERENCE_LENGTH) {
            throw new InvalidArgumentException("PaymentSession: the provider {$which} reference must be not blank and at most ".Payment::MAX_PROVIDER_REFERENCE_LENGTH.' characters.');
        }
    }

    private function refused(string $to): LogicException
    {
        return new LogicException("PaymentSession is {$this->status->value}; it cannot be {$to}.");
    }
}
