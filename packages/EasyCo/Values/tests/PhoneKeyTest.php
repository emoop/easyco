<?php

namespace EasyCo\Values\Tests;

use EasyCo\Values\InvalidValue;
use EasyCo\Values\PhoneKey;
use EasyCo\Values\PhoneNumber;
use EasyCo\Values\UnverifiedPhone;
use PHPUnit\Framework\TestCase;

final class PhoneKeyTest extends TestCase
{
    public function test_a_phone_number_is_its_e164_form_and_its_key_is_the_same_string(): void
    {
        $number = PhoneNumber::fromVerifiedParts('+359888123456', 'BG', 'MOBILE', false);

        $this->assertSame('+359888123456', $number->e164());
        $this->assertSame('+359888123456', $number->key());
        $this->assertSame('BG', $number->region());
        $this->assertFalse($number->isFixedLine());
        $this->assertTrue($number->equals(PhoneNumber::fromVerifiedParts('+359888123456', 'BG', 'MOBILE', false)));
        $this->assertTrue(PhoneKey::isKey($number->key()));
    }

    public function test_a_phone_number_refuses_anything_that_is_not_e164(): void
    {
        foreach (['0888123456', '+0888123456', '+359 888 123 456', '888123456', ''] as $bad) {
            try {
                PhoneNumber::fromVerifiedParts($bad, 'BG', 'MOBILE', false);
                $this->fail($bad.' is no E.164 number');
            } catch (InvalidValue $e) {
                $this->assertSame('phone.invalid', $e->reason());
            }
        }
    }

    public function test_an_unverified_phone_is_u_and_its_last_nine_digits(): void
    {
        $this->assertSame('u:888123456', UnverifiedPhone::tryFrom('0888 123 456')?->key());
        $this->assertSame('u:888123456', UnverifiedPhone::tryFrom('00359-888-123-456')?->key());
        $this->assertNull(UnverifiedPhone::tryFrom('1234567'), 'fewer than nine digits is no value');
        $this->assertNull(UnverifiedPhone::tryFrom('call me'));
        $this->assertNull(UnverifiedPhone::tryFrom(null));
    }

    public function test_the_two_key_types_have_two_shapes_that_never_meet(): void
    {
        $this->assertTrue(PhoneKey::isKey('+359888123456'));
        $this->assertTrue(PhoneKey::isKey('u:888123456'));
        $this->assertFalse(PhoneKey::isKey('888123456'), 'the old bare nine digits are no key');
        $this->assertFalse(PhoneKey::isKey('u:88812345'));
        $this->assertFalse(PhoneKey::isKey('+0123456'));
        $this->assertFalse(PhoneKey::isKey(null));
        $this->assertSame(1, preg_match('/'.PhoneKey::SQL_REGEXP.'/', '+359888123456'));
        $this->assertSame(1, preg_match('/'.PhoneKey::SQL_REGEXP.'/', 'u:888123456'));
        $this->assertSame(0, preg_match('/'.PhoneKey::SQL_REGEXP.'/', '888123456'));
    }

    public function test_a_stored_value_keys_as_itself_when_it_is_e164_and_as_unverified_otherwise(): void
    {
        $this->assertSame('+359888123456', PhoneKey::forStored('+359888123456'));
        $this->assertSame('u:888123456', PhoneKey::forStored('0888123456'));
        $this->assertNull(PhoneKey::forStored('12345'));
        $this->assertNull(PhoneKey::forStored(null));
    }
}
