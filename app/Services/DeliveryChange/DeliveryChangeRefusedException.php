<?php

namespace App\Services\DeliveryChange;

use EasyCo\Pricing\Money;
use RuntimeException;

/** A delivery change that is not allowed: a closed code (its sentence is `orders.delivery_change.refused.<code>`), never personal data. */
final class DeliveryChangeRefusedException extends RuntimeException
{
    public const SHIPPED = 'shipped';

    public const NOT_EDITABLE = 'not_editable';

    public const VOUCHER_LIVE = 'voucher_live';

    public const VOUCHER_UNCLEAR = 'voucher_unclear';

    public const UNRECONCILED = 'unreconciled';

    public const NOTHING_CHANGED = 'nothing_changed';

    public const NO_METHOD = 'no_method';

    public const METHOD_REQUIRED = 'method_required';

    public const POINT_UNAVAILABLE = 'point_unavailable';

    public const POINT_REQUIRED = 'point_required';

    public const PRICE_CHANGED = 'price_changed';

    public const PAYMENT_METHOD_UNAVAILABLE = 'payment_method_unavailable';

    public const PAYMENT_NOT_ANSWERED = 'payment_not_answered';

    /** PAY-2: an unpaid online payment: the total cannot change. */
    public const ONLINE_PAYMENT_UNPAID = 'online_payment_unpaid';

    public const PRICE_NOT_ALLOWED = 'price_not_allowed';

    public const PRICE_INVALID = 'price_invalid';

    public const PRICE_REASON_REQUIRED = 'price_reason_required';

    private function __construct(public readonly string $reason, public readonly ?Money $price = null)
    {
        parent::__construct('Delivery change refused: '.$reason);
    }

    public static function because(string $reason): self
    {
        return new self($reason);
    }

    public static function priceChanged(Money $price): self
    {
        return new self(self::PRICE_CHANGED, $price);
    }
}
