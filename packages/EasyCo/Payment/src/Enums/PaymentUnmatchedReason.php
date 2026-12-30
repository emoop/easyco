<?php

namespace EasyCo\Payment\Enums;

/** Why money that did arrive through a session did not settle its payment. A closed list: stored as a code, shown to staff as a sentence. */
enum PaymentUnmatchedReason: string
{
    /** The order was already cancelled or refunded. */
    case ORDER_CLOSED = 'order_closed';
    /** The order's money is already in: this is a second one. */
    case ALREADY_PAID = 'already_paid';
    /** The payment was voided or failed. */
    case PAYMENT_NOT_OPEN = 'payment_not_open';
    /** The amount or the currency is not the payment's own. */
    case AMOUNT_MISMATCH = 'amount_mismatch';
}
