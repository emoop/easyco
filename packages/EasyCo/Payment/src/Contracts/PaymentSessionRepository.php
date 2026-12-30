<?php

namespace EasyCo\Payment\Contracts;

use EasyCo\Payment\PaymentSession;

interface PaymentSessionRepository
{
    public function save(PaymentSession $session): void;

    /** By OUR id, the one the provider sends back. */
    public function findByPublicId(string $publicId): ?PaymentSession;

    /** The same row, locked until the open transaction ends. The order's row is locked first, always. */
    public function findByPublicIdForUpdate(string $publicId): ?PaymentSession;

    /** The payment's CREATING or OPEN session; the database allows one at most. */
    public function findLiveForPayment(string $paymentId): ?PaymentSession;
}
