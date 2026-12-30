<?php

namespace EasyCo\Payment\Persistence\Eloquent;

use EasyCo\Payment\Contracts\PaymentSessionRepository;
use EasyCo\Payment\Enums\PaymentMode;
use EasyCo\Payment\Enums\PaymentSessionStatus;
use EasyCo\Payment\Enums\PaymentUnmatchedReason;
use EasyCo\Payment\PaymentSession;
use EasyCo\Pricing\Money;

/** Maps PaymentSession onto `payment_sessions`. A unique violation surfaces as the raw QueryException, as in EloquentPaymentRepository: the caller decides. */
final class EloquentPaymentSessionRepository implements PaymentSessionRepository
{
    public function save(PaymentSession $session): void
    {
        $model = $session->id() !== null ? PaymentSessionModel::findOrFail($session->id()) : new PaymentSessionModel();

        $model->public_id = $session->publicId();
        $model->payment_id = $session->paymentId();
        $model->order_id = $session->orderId();
        $model->method = $session->method();
        $model->mode = $session->mode()->value;
        $model->amount_minor = $session->amount()->minorValue();
        $model->amount_currency = $session->amount()->currency()->code();
        $model->provider_session_reference = $session->providerSessionReference();
        $model->status = $session->status()->value;
        $model->expires_at = $session->expiresAt();
        $model->created_at = $session->createdAt();
        $model->paid_at = $session->paidAt();
        $model->provider_payment_reference = $session->providerPaymentReference();
        $model->paid_amount_minor = $session->paidAmount()?->minorValue();
        $model->paid_amount_currency = $session->paidAmount()?->currency()->code();
        $model->unmatched_reason = $session->unmatchedReason()?->value;

        $model->save();

        if ($session->id() === null) {
            $session->assignId((string) $model->id);
        }
    }

    public function findByPublicId(string $publicId): ?PaymentSession
    {
        return $this->toDomain(PaymentSessionModel::where('public_id', $publicId)->first());
    }

    public function findByPublicIdForUpdate(string $publicId): ?PaymentSession
    {
        return $this->toDomain(PaymentSessionModel::where('public_id', $publicId)->lockForUpdate()->first());
    }

    public function findLiveForPayment(string $paymentId): ?PaymentSession
    {
        return $this->toDomain(PaymentSessionModel::where('payment_id', $paymentId)
            ->whereIn('status', [PaymentSessionStatus::CREATING->value, PaymentSessionStatus::OPEN->value])
            ->first());
    }

    private function toDomain(?PaymentSessionModel $model): ?PaymentSession
    {
        if ($model === null) {
            return null;
        }

        return PaymentSession::reconstituteFromStorage(
            id: (string) $model->id,
            publicId: $model->public_id,
            paymentId: (string) $model->payment_id,
            orderId: (string) $model->order_id,
            method: $model->method,
            mode: PaymentMode::from($model->mode),
            amount: Money::fromMinorUnits((int) $model->amount_minor, $model->amount_currency),
            createdAt: $model->created_at,
            status: PaymentSessionStatus::from($model->status),
            providerSessionReference: $model->provider_session_reference,
            expiresAt: $model->expires_at,
            paidAt: $model->paid_at,
            providerPaymentReference: $model->provider_payment_reference,
            paidAmount: $model->paid_amount_minor !== null ? Money::fromMinorUnits((int) $model->paid_amount_minor, $model->paid_amount_currency) : null,
            unmatchedReason: $model->unmatched_reason !== null ? PaymentUnmatchedReason::from($model->unmatched_reason) : null,
        );
    }
}
