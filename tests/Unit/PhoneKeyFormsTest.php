<?php

namespace Tests\Unit;

use App\Services\PhoneNumbers;
use App\Services\PromotionCustomer;
use EasyCo\Order\IdentityKeys;
use PHPUnit\Framework\TestCase;

/**
 * SEC-5b.1 point 3: a CHARACTERIZATION of today's phone keys (it pins what the code does, it does not say it is right; the fix is SEC-5e).
 *
 * IdentityKeys::phone() keeps an E.164 number exactly and reduces anything else to its last 9 digits, so the SAME Bulgarian mobile gives TWO keys
 * depending on whether it reached the key already parsed to E.164. Every order stored since PH-1 carries the E.164 key; a key built from a number
 * that was NOT parsed first (no country to parse it against) never equals it.
 */
class PhoneKeyFormsTest extends TestCase
{
    private const E164 = '+359888000031';

    public function test_the_same_mobile_gives_two_keys_depending_on_whether_it_was_parsed_first(): void
    {
        $this->assertSame(self::E164, IdentityKeys::phone(self::E164));
        $this->assertSame('888000031', IdentityKeys::phone('0888000031'));
        $this->assertSame('888000031', IdentityKeys::phone('0888 000 031'));
        // written internationally but with spaces: not the E.164 pattern, so the digits fallback as well
        $this->assertSame('888000031', IdentityKeys::phone('+359 888 000 031'));

        $this->assertNotSame(IdentityKeys::phone(self::E164), IdentityKeys::phone('0888000031'));
    }

    public function test_parsing_against_a_country_first_gives_the_one_key_and_without_a_country_it_falls_back(): void
    {
        $this->assertSame(self::E164, PhoneNumbers::identityKey('0888000031', 'BG'));
        $this->assertSame(self::E164, PhoneNumbers::identityKey('+359 888 000 031', 'BG'));
        $this->assertSame(self::E164, PhoneNumbers::identityKey('+359 888 000 031', null), 'an international number needs no country');

        // No country (StoreCountry::currentOrNull() unset for OrderBlockService; `$validated['country']` absent with `address_id` in
        // CheckoutController::store): a national number is not parsed and stays, or keys, as its digits.
        $this->assertNull(PhoneNumbers::e164('0888000031', null));
        $this->assertSame('888000031', PhoneNumbers::identityKey('0888000031', null));
    }

    public function test_the_promotion_customer_keys_the_phone_it_is_given_without_parsing_it(): void
    {
        $this->assertSame(self::E164, PromotionCustomer::of(null, null, self::E164)->phoneKey);
        $this->assertSame('888000031', PromotionCustomer::of(null, null, '0888000031')->phoneKey);
    }
}
