<?php

namespace App\Enums;

/** What App\Services\ProviderPaymentRecorder did with the money a provider reported. */
enum ProviderPaymentOutcome: string
{
    /** The payment is settled now, and this call did it. */
    case CAPTURED = 'captured';
    /** The money is recorded on its session, and the payment is not settled by it: a person has to decide (the session says why). */
    case UNMATCHED = 'unmatched';
    /** The same money was recorded before. Nothing was written. */
    case ALREADY_RECORDED = 'already_recorded';
    /** The session, or the provider's payment, already stands for OTHER money. Nothing was written, an error was logged. */
    case CONFLICT = 'conflict';
    /** Not a payment of this shop as far as we can tell. Nothing was written: two shops may share one provider account. */
    case UNKNOWN = 'unknown';
}
