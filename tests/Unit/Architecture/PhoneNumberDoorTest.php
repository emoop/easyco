<?php

namespace Tests\Unit\Architecture;

use Tests\TestCase;

/**
 * VAL-3 (validation-architecture.md §3.1, «Phone number + key»): a phone number is read ONCE, by `App\Services\PhoneNumbers::parse(raw, country)`, which is the only builder of an
 * `EasyCo\Values\PhoneNumber`; its identity key comes from `App\Services\PhoneKeys::for(raw, deliveryCountry)` (an `UnverifiedPhone` key for a value that cannot be read). The old
 * `IdentityKeys::phone()` (the last nine digits) is gone. Here: no `IdentityKeys::phone(`, no `new PhoneNumber(` / `fromVerifiedParts(` outside `PhoneNumbers`, no `PhoneKey::forE164(` /
 * `forUnverifiedDigits(` outside the value classes, and no new place that strips a phone to its digits (the three below are display or fragment uses, not keys). The scanner is tested on
 * its own, further down.
 */
class PhoneNumberDoorTest extends TestCase
{
    use ValueDoorSources;

    /** file => the hits it may hold, and why. */
    private const PINNED = [
        'app/Customers/CustomerListQuery.php' => 1, // the digits of a SEARCH TERM, matched as a fragment of a stored phone (not a key)
        'app/Services/OrderBlockMasker.php' => 1, // the last three digits of a phone for display (the mask), not a key
        'app/Services/PhoneNumbers.php' => 1, // THE builder: PhoneNumber::fromVerifiedParts
        'app/Storefront/CheckoutHeader/CheckoutHeaderValidator.php' => 1, // the length of a number the design form shows as an international number, not a key
        'packages/EasyCo/Values/src/PhoneNumber.php' => 1, // the key of a read number
        'packages/EasyCo/Values/src/UnverifiedPhone.php' => 2, // THE digits of an unreadable value, and its key
    ];

    public function test_a_phone_is_read_and_keyed_only_through_the_phone_classes(): void
    {
        $this->assertSame(self::PINNED, $this->doorHits(ValueDoorScanner::phone(...)), 'a phone is read or keyed outside PhoneNumbers / PhoneKeys: use PhoneNumbers::parse(raw, country) and PhoneKeys::for(raw, deliveryCountry)');
    }

    // ---- the scanner ----

    public function test_the_scanner_finds_each_way_around_the_door(): void
    {
        $source = <<<'PHP'
        <?php
        $a = IdentityKeys::phone($phone);
        $b = preg_replace('/\D/', '', $phone);
        $c = preg_replace('/[^0-9]+/', '', $request->input('phone'));
        $d = new PhoneNumber('+359888123456', 'BG', 'MOBILE', false);
        $e = PhoneNumber::fromVerifiedParts('+359888123456', 'BG', 'MOBILE', false);
        $f = PhoneKey::forE164('+359888123456');
        $g = PhoneKey::forUnverifiedDigits('888123456');
        PHP;

        $what = array_column(ValueDoorScanner::phone($source), 'what');

        $this->assertSame([
            'IdentityKeys::phone(',
            'a phone stripped to its digits',
            'a phone stripped to its digits',
            'new PhoneNumber(',
            'PhoneNumber::fromVerifiedParts(',
            'PhoneKey::forE164(',
            'PhoneKey::forUnverifiedDigits(',
        ], $what);
    }

    public function test_the_scanner_leaves_the_allowed_forms_alone(): void
    {
        $source = <<<'PHP'
        <?php
        // IdentityKeys::phone($x) and preg_replace('/\D/', '', $phone) in a comment are not code
        $a = PhoneKeys::for($phone, 'BG');
        $b = PhoneNumbers::parse($phone, 'BG')?->e164();
        $c = preg_replace('/\D/', '', $postcode);
        $d = preg_replace('/\s+/', ' ', $phone);
        $e = PhoneKey::isE164($key);
        $f = $this->preg_replace('/\D/', '', $phone);
        $g = new PhoneNumbers();
        PHP;

        $this->assertSame([], ValueDoorScanner::phone($source));
    }
}
