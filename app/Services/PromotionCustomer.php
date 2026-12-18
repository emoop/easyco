<?php

namespace App\Services;

use EasyCo\Order\IdentityKeys;

/**
 * SEC-4a (owner decision 1): WHO a promotion's per-customer rules are checked for. A customer is the account OR the normalised email OR the
 * normalised phone: an earlier redemption or order matching ANY of them is this customer's (PromotionCustomerHistory).
 *
 * The keys are the orders' own identity keys (EasyCo\Order\IdentityKeys: the email trimmed and lower-cased; the phone as E.164 when the checkout's
 * parser already made it so, which is what CheckoutController stores), so they compare directly with `orders.email_key` / `orders.phone_key`.
 *
 * The cart (before checkout) knows only the account: a guest there is a customer with no identity at all, and the per-customer rules cannot refuse
 * it yet; the checkout knows the email and the phone, and checks again, softly and then under the lock.
 */
final class PromotionCustomer
{
    private function __construct(
        public readonly ?string $accountId,
        public readonly ?string $emailKey,
        public readonly ?string $phoneKey,
    ) {
    }

    /** @param  string|null  $deliveryCountry  the country the order is delivered to: a national phone is read in it (PhoneKeys); an E.164 phone needs none */
    public static function of(?string $accountId, ?string $email = null, ?string $phone = null, ?string $deliveryCountry = null): self
    {
        return new self(
            $accountId !== null && $accountId !== '' ? $accountId : null,
            IdentityKeys::email($email),
            PhoneKeys::for($phone, $deliveryCountry),
        );
    }

    /** a guest in the cart: nothing to count against */
    public function isAnonymous(): bool
    {
        return $this->accountId === null && $this->emailKey === null && $this->phoneKey === null;
    }
}
