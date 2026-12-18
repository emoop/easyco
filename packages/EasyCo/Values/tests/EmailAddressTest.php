<?php

namespace EasyCo\Values\Tests;

use EasyCo\Values\EmailAddress;
use EasyCo\Values\InvalidValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmailAddressTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function normal(): array
    {
        return [
            'lower-cased' => ['Maria.Petrova@Gmail.COM', 'maria.petrova@gmail.com'],
            'trimmed' => ["  a@b.bg \n", 'a@b.bg'],
            'gmail dots stay as typed' => ['m.p@gmail.com', 'm.p@gmail.com'],
            'plus tags stay as typed' => ['m+shop@gmail.com', 'm+shop@gmail.com'],
            'a Cyrillic-free upper case domain' => ['USER@EXAMPLE.COM', 'user@example.com'],
        ];
    }

    #[DataProvider('normal')]
    public function test_an_address_is_trimmed_and_lower_cased_and_nothing_cleverer(string $raw, string $expected): void
    {
        $email = EmailAddress::from($raw);

        $this->assertSame($expected, $email->value());
        $this->assertSame($expected, $email->key(), 'the key is the whole normal form');
        $this->assertSame($expected, (string) $email);
    }

    /** @return array<string, array{0: string}> */
    public static function refused(): array
    {
        return [
            'empty' => [''],
            'blank' => ['   '],
            'no at sign' => ['not-an-email'],
            'two at signs' => ['a@b@c.bg'],
            'a space inside' => ['a b@c.bg'],
            'no domain' => ['a@'],
            'a header break' => ["a@b.bg\r\nBcc: x@y.bg"],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_value_that_is_no_address_is_refused_with_a_stable_code(string $raw): void
    {
        try {
            EmailAddress::from($raw);
            $this->fail('accepted');
        } catch (InvalidValue $e) {
            $this->assertSame('email.invalid', $e->reason());
        }

        $this->assertNull(EmailAddress::tryFrom($raw));
    }

    public function test_the_length_boundary_is_254_everywhere(): void
    {
        $local = str_repeat('a', 64);
        $domain = str_repeat('d', 63).'.'.str_repeat('e', 63).'.'.str_repeat('f', 57).'.com';
        $at254 = $local.'@'.$domain;
        $this->assertSame(254, strlen($at254), 'the fixture is exactly at the limit');

        $this->assertSame($at254, EmailAddress::from($at254)->value());
        $this->assertSame($at254, EmailAddress::from($at254)->key(), 'a valid address fits its key whole: it is never cut');

        $at255 = $local.'@'.$domain.'x';
        $this->assertSame(255, strlen($at255));

        try {
            EmailAddress::from($at255);
            $this->fail('255 characters are one too many');
        } catch (InvalidValue $e) {
            $this->assertSame('email.too_long', $e->reason());
        }

        $this->assertNull(EmailAddress::tryFrom($at255));
        $this->assertSame(254, EmailAddress::MAX_LENGTH);
    }

    public function test_the_normal_form_alone_does_not_judge_validity(): void
    {
        // a lookup of a mistyped address still needs one form to compare (lock-outs, the login)
        $this->assertSame('not an email', EmailAddress::normalise('  Not An Email '));
        $this->assertNull(EmailAddress::tryFrom(null));
    }

    public function test_the_domain_and_equality(): void
    {
        $a = EmailAddress::from('A@Example.com');

        $this->assertSame('example.com', $a->domain());
        $this->assertTrue($a->equals(EmailAddress::from(' a@EXAMPLE.com')));
        $this->assertFalse($a->equals(EmailAddress::from('b@example.com')));
    }
}
