<?php

namespace Tests\Unit;

use App\Services\PhoneKeys;
use App\Services\PhoneNumbers;
use App\Services\PromotionCustomer;
use EasyCo\Values\PhoneKey;
use EasyCo\Values\PhoneNumber;
use EasyCo\Values\UnverifiedPhone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * VAL-3 (validation-architecture.md §3.1, «Phone number + its identity key»): ONE key. Before, `IdentityKeys::phone()` (E.164 as itself, anything else the last nine digits)
 * and `PhoneNumbers::identityKey()` (parsed first) gave the SAME Bulgarian mobile two keys; the characterization that pinned that (SEC-5b.1) is replaced by what it asked for.
 *
 * A key is `PhoneNumber::key()` (the E.164 form) for a number read in the country it is DELIVERED to, or `UnverifiedPhone::key()` (`u:` and nine digits) for a legacy value that
 * cannot be read. `PhoneKeys::for()` is the one entry the callers use.
 */
class PhoneKeyFormsTest extends TestCase
{
    private const E164 = '+359888000031';

    /** @return array<string, array{0: string}> */
    public static function spellings(): array
    {
        return [
            'E.164' => ['+359888000031'],
            'international, with spaces' => ['+359 888 000 031'],
            'international with 00' => ['00359888000031'],
            'national with the zero' => ['0888000031'],
            'national with the zero, spaced' => ['0888 000 031'],
            'national without the zero' => ['888000031'],
            'with brackets and dashes' => ['(0888) 000-031'],
        ];
    }

    #[DataProvider('spellings')]
    public function test_every_spelling_of_one_bulgarian_mobile_is_one_key_in_a_bulgarian_delivery(string $raw): void
    {
        $this->assertSame(self::E164, PhoneKeys::for($raw, 'BG'));
    }

    public function test_a_number_written_internationally_needs_no_country_and_a_national_one_does(): void
    {
        $this->assertSame(self::E164, PhoneKeys::for('+359 888 000 031', null));
        $this->assertSame(self::E164, PhoneKeys::for('00359888000031', null));

        // no country: a national number is not read, so it is an UNVERIFIED value with a key of its own, never the E.164 one
        $this->assertNull(PhoneNumbers::parse('0888000031', null));
        $this->assertSame('u:888000031', PhoneKeys::for('0888000031', null));
        $this->assertNotSame(self::E164, PhoneKeys::for('0888000031', null));
    }

    public function test_a_greek_national_number_in_a_bulgarian_shop_is_keyed_by_the_country_it_is_delivered_to(): void
    {
        // 691 234 5678 is a Greek mobile when read in Greece, and no Bulgarian number: the store's country is not what decides
        $greek = '6912345678';

        $this->assertSame('+306912345678', PhoneKeys::for($greek, 'GR'));
        $this->assertSame('+306912345678', PhoneKeys::for('0030 691 234 5678', 'BG'), 'the same number written internationally is the same key in any delivery');
        $this->assertNotSame(PhoneKeys::for($greek, 'GR'), PhoneKeys::for($greek, 'BG'), 'read in Bulgaria it is not that number');
    }

    public function test_an_unreadable_legacy_value_has_its_own_key_type_and_is_never_mixed_with_a_number(): void
    {
        $key = PhoneKeys::for('123456789', 'BG');

        $this->assertSame('u:123456789', $key);
        $this->assertSame($key, UnverifiedPhone::tryFrom('12-34-56-789')?->key());
        $this->assertTrue(PhoneKey::isKey($key));
        $this->assertFalse(PhoneKey::isE164($key));
        // the last nine digits of a Bulgarian number are NOT its unverified key: the two types can never meet
        $this->assertNotSame(PhoneKeys::for('0888000031', 'BG'), PhoneKeys::for('888000031 ', null));
        $this->assertNull(PhoneKeys::for('1234567', 'BG'), 'fewer than nine digits and unreadable: no key');
        $this->assertNull(PhoneKeys::for('', 'BG'));
        $this->assertNull(PhoneKeys::for(null, 'BG'));
    }

    public function test_a_stored_value_keys_as_itself_when_it_is_e164_and_as_unverified_otherwise(): void
    {
        $this->assertSame(self::E164, PhoneKey::forStored(self::E164));
        $this->assertSame('u:888000031', PhoneKey::forStored('0888000031'));
        $this->assertNull(PhoneKey::forStored('12345'));
    }

    public function test_the_key_of_a_phone_number_is_its_e164_form_and_the_object_has_one_builder(): void
    {
        $number = PhoneNumbers::parse('0888 000 031', 'BG');

        $this->assertInstanceOf(PhoneNumber::class, $number);
        $this->assertSame(self::E164, $number->e164());
        $this->assertSame(self::E164, $number->key());
        $this->assertSame('BG', $number->region());
        $this->assertSame('MOBILE', $number->type());
        $this->assertTrue($number->equals(PhoneNumbers::parse('+359888000031', null)));
    }

    public function test_the_promotion_customer_and_the_order_key_agree(): void
    {
        $this->assertSame(self::E164, PromotionCustomer::of(null, null, self::E164)->phoneKey);
        $this->assertSame(self::E164, PromotionCustomer::of(null, null, '0888000031', 'BG')->phoneKey);
        $this->assertSame('u:888000031', PromotionCustomer::of(null, null, '0888000031')->phoneKey, 'a national number with no country is not read');
        $this->assertSame(PhoneKeys::for('0888000031', 'BG'), PromotionCustomer::of(null, null, '0888000031', 'BG')->phoneKey);
    }
}
