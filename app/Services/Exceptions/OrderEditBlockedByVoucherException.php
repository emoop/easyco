<?php

namespace App\Services\Exceptions;

use RuntimeException;

/**
 * COUR-3a.6 part D: an order edit is refused because the order has a LIVE voucher (shipment) at a courier and is `confirmed` or `shipped`. A closed refusal of
 * the app layer (the Order package knows nothing about shipments). The merchant-facing sentence is `shipments.edit_blocked`.
 */
final class OrderEditBlockedByVoucherException extends RuntimeException
{
    public static function forOrder(string $orderId): self
    {
        return new self("Order \"{$orderId}\" cannot be edited while it has a live voucher (reason: voucher_live).");
    }

    public function reason(): string
    {
        return 'voucher_live';
    }
}
