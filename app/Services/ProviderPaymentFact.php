<?php

namespace App\Services;

use DateTimeImmutable;
use EasyCo\Payment\Enums\PaymentMode;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use InvalidArgumentException;

/**
 * «THE PROVIDER, ASKED BY US, SAYS THIS MONEY IS IN.»
 *
 * The body of a webhook is NEVER enough to build one: anybody can send a request, and a real one can be old. The caller takes only
 * the id out of it, fetches the state from the provider with the shop's own key, and builds the fact from THAT answer. The same holds
 * for what the customer's browser brings back from the payment page.
 */
final readonly class ProviderPaymentFact
{
    public function __construct(
        /** PaymentSession::publicId(): the id we gave the provider, as the provider returned it. */
        public string $publicId,
        public string $providerSessionReference,
        public string $providerPaymentReference,
        public string $method,
        public PaymentMode $mode,
        /** What was really paid. */
        public Money $amount,
        public DateTimeImmutable $capturedAt,
    ) {
        foreach (['providerSessionReference' => $providerSessionReference, 'providerPaymentReference' => $providerPaymentReference] as $name => $reference) {
            if (trim($reference) === '' || mb_strlen($reference) > Payment::MAX_PROVIDER_REFERENCE_LENGTH) {
                throw new InvalidArgumentException("ProviderPaymentFact: {$name} must be not blank and at most ".Payment::MAX_PROVIDER_REFERENCE_LENGTH.' characters.');
            }
        }

        if (! $amount->isPositive()) {
            throw new InvalidArgumentException('ProviderPaymentFact: the amount must be positive.');
        }
    }
}
