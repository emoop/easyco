<?php

namespace EasyCo\Payment\Enums;

/** The life of one hosted payment page. The allowed moves are the named methods of EasyCo\Payment\PaymentSession. */
enum PaymentSessionStatus: string
{
    /** Ours only: the row exists, the provider has not answered yet. */
    case CREATING = 'creating';
    /** The provider opened the page and told us its reference and expiry. */
    case OPEN = 'open';
    case EXPIRED = 'expired';
    /** Money came in through it. Final. */
    case PAID = 'paid';
}
