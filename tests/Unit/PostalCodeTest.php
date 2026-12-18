<?php

namespace Tests\Unit;

use App\Rules\ValidPostalCode;
use App\Services\PostalCodes;
use EasyCo\Values\PostalCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * VAL-3b (validation-architecture.md §3.1, «Postcode»): the ONE postal-code rule, `PostalCodes::parse($raw, $country)` and the value it builds, `EasyCo\Values\PostalCode`. Bulgaria is four
 * digits (BgPostcodes owns the pattern); any other country is 1 to 12 characters of letters, digits, a space and a hyphen with at least one letter or digit; a country is needed to judge.
 */
class PostalCodeTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function accepted(): array
    {
        return [
            'Bulgaria, four digits' => ['1000', 'BG', '1000'],
            'spaces inside and around are dropped for Bulgaria' => [' 1 000 ', 'BG', '1000'],
            'no-break space' => ["1\u{00A0}000", 'BG', '1000'],
            'country in lower case' => ['6450', 'bg', '6450'],
            'a foreign code keeps one space, upper-case' => ['sw1a   1aa', 'GB', 'SW1A 1AA'],
            'a foreign code as written' => ['SW1A 1AA', 'GB', 'SW1A 1AA'],
            'digits only' => ['10115', 'DE', '10115'],
            'with a hyphen' => ['00-950', 'PL', '00-950'],
            'twelve characters' => ['AB12 CD34 EF', 'XX', 'AB12 CD34 EF'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_a_valid_code_is_read_in_its_normal_form(string $raw, string $country, string $value): void
    {
        $code = PostalCodes::parse($raw, $country);

        $this->assertInstanceOf(PostalCode::class, $code);
        $this->assertSame($value, $code->value());
        $this->assertSame(strtoupper($country), $code->country());
    }

    /** @return array<string, array{?string, ?string}> */
    public static function refused(): array
    {
        return [
            'Bulgaria, letters' => ['ABCD', 'BG'],
            'Bulgaria, five digits' => ['12345', 'BG'],
            'Bulgaria, three digits' => ['123', 'BG'],
            'Bulgaria, a hyphen' => ['10-00', 'BG'],
            'no country' => ['1000', null],
            'a blank country' => ['1000', '  '],
            'a country that is not two letters' => ['1000', 'BGR'],
            'thirteen characters' => ['1234567890123', 'DE'],
            'markup' => ['<b>1</b>', 'DE'],
            'a control character inside' => ["10\x0011", 'DE'],
            'nothing but separators' => ['- -', 'DE'],
            'empty' => ['', 'DE'],
            'null' => [null, 'DE'],
            'a semicolon' => ['10115;', 'DE'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_value_that_is_not_a_postcode_of_the_country_is_refused(?string $raw, ?string $country): void
    {
        $this->assertNull(PostalCodes::parse($raw, $country));
        $this->assertFalse(PostalCodes::isValid($raw, $country));
    }

    public function test_a_trailing_newline_is_trimmed_like_any_space(): void
    {
        $this->assertSame('10115', PostalCodes::parse("10115\n", 'DE')?->value());
    }

    public function test_the_two_normal_forms_are_the_postal_codes_and_nobody_elses(): void
    {
        $this->assertSame('SW1A 1AA', PostalCode::normalise("  sw1a \t 1aa "));
        $this->assertSame('SW1A1AA', PostalCode::compact(' sw1a 1aa '));
        $this->assertSame(PostalCode::compact('SW1A 1AA'), PostalCode::compact("sw1a\u{00A0}1aa"));
        $this->assertTrue(PostalCodes::parse('SW1A 1AA', 'GB')->equals(PostalCodes::parse('sw1a1aa', 'GB')));
        $this->assertFalse(PostalCodes::parse('1000', 'BG')->equals(PostalCodes::parse('1000', 'DE')));
        $this->assertSame('SW1A1AA', PostalCodes::parse('sw1a 1aa', 'GB')->key());
    }

    public function test_normalised_gives_the_stored_form_and_leaves_what_it_cannot_read_as_it_came(): void
    {
        $this->assertSame('1000', PostalCodes::normalised(' 1 000', 'BG'));
        $this->assertSame('12345', PostalCodes::normalised('12345', 'BG'), 'a caller that has not validated gets its value back, not a guess');
    }

    // ---- the Laravel rule ----------------------------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $data */
    private function failsWith(array $data, ?ValidPostalCode $rule = null): ?string
    {
        $messages = [];
        $rule ??= new ValidPostalCode('country');
        $rule->setData($data)->validate('postal_code', $data['postal_code'] ?? null, function (string $message) use (&$messages) {
            $messages[] = $message;

            return new class
            {
                public function translate(): void {}
            };
        });

        return $messages[0] ?? null;
    }

    public function test_the_rule_names_the_reason_and_lets_a_blank_value_to_the_required_rule(): void
    {
        $this->assertNull($this->failsWith(['postal_code' => '1000', 'country' => 'BG']));
        $this->assertNull($this->failsWith(['postal_code' => '', 'country' => 'BG']), 'a blank one is for the required rule');
        $this->assertSame('storefront.checkout_postal_code_invalid', $this->failsWith(['postal_code' => '12345', 'country' => 'BG']));
        $this->assertSame('storefront.postal_code_invalid', $this->failsWith(['postal_code' => '<b>', 'country' => 'DE']));
        $this->assertSame('storefront.postal_code_needs_country', $this->failsWith(['postal_code' => '1000']), 'no country: refused, never let through');
        $this->assertSame('storefront.postal_code_needs_country', $this->failsWith(['postal_code' => '1000', 'country' => '']));
        $this->assertSame('storefront.postal_code_invalid', $this->failsWith(['postal_code' => ['x']]));
    }

    public function test_the_rule_reads_a_dotted_country_field_and_a_fixed_country(): void
    {
        $this->assertNull($this->failsWith(['postal_code' => '12345', 'invoice' => ['country' => 'DE']], new ValidPostalCode('invoice.country')));
        $this->assertSame('storefront.checkout_postal_code_invalid', $this->failsWith(['postal_code' => '12345', 'invoice' => ['country' => 'bg']], new ValidPostalCode('invoice.country')));
        $this->assertNull($this->failsWith(['postal_code' => '1000'], ValidPostalCode::forCountry('bg')));
        $this->assertSame('storefront.postal_code_needs_country', $this->failsWith(['postal_code' => '1000'], ValidPostalCode::forCountry(null)));
    }
}
