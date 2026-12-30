<?php

namespace App\Orders;

use EasyCo\Payment\Enums\RefundChannel;
use EasyCo\Payment\Registry\PaymentMethodRegistry;
use EasyCo\Payment\Registry\PaymentSettlement;

/**
 * THE ONE READER, in app/, of how a payment method's money arrives (PAY-2): the order rules ask here, never a method's name.
 * A code with no descriptor is fail-closed: nothing is collected on delivery, no receipt is recorded for it and staff cannot
 * settle it.
 */
final class PaymentMethodRules
{
    public function __construct(private readonly PaymentMethodRegistry $registry) {}

    public function collectedOnDelivery(string $method): bool
    {
        return $this->registry->find($method)?->settlement === PaymentSettlement::ON_DELIVERY;
    }

    public function recordsBankReceipts(string $method): bool
    {
        return $this->registry->find($method)?->settlement === PaymentSettlement::BANK_RECEIPT;
    }

    /** True when only a provider can say the money is in: a PROVIDER method, or a code nothing describes. */
    public function settledByProviderOnly(string $method): bool
    {
        $settlement = $this->registry->find($method)?->settlement;

        return $settlement === null || $settlement === PaymentSettlement::PROVIDER;
    }

    /** @return list<string> the codes of the methods paid by a bank transfer staff record, for SQL */
    public function bankReceiptCodes(): array
    {
        $codes = [];

        foreach ($this->registry->all() as $descriptor) {
            if ($descriptor->settlement === PaymentSettlement::BANK_RECEIPT) {
                $codes[] = $descriptor->code;
            }
        }

        return $codes;
    }

    /** The payout channel offered first: cash for money collected on delivery, the bank for everything else. */
    public function defaultRefundChannel(string $method): RefundChannel
    {
        return $this->collectedOnDelivery($method) ? RefundChannel::CASH : RefundChannel::BANK;
    }
}
