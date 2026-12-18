<?php

namespace EasyCo\Account\Tests;

use DateTimeImmutable;
use EasyCo\Account\Account;
use EasyCo\Values\EmailAddress;
use EasyCo\Values\InvalidValue;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class AccountTest extends TestCase
{
    public function test_registering_with_a_valid_email_and_password_hash_succeeds(): void
    {
        $account = Account::register(EmailAddress::from('user@example.com'), 'a-hashed-value');

        $this->assertNull($account->id());
        $this->assertSame('user@example.com', $account->email()->value());
        $this->assertSame('a-hashed-value', $account->passwordHash());
    }

    public function test_email_is_normalized_to_lowercase(): void
    {
        $account = Account::register(EmailAddress::from('Foo@Example.com'), 'a-hashed-value');

        $this->assertSame('foo@example.com', $account->email()->value());
    }

    public function test_an_invalid_email_format_is_rejected_by_the_value_object_before_an_account_exists(): void
    {
        $this->expectException(InvalidValue::class);

        Account::register(EmailAddress::from('not-an-email'), 'a-hashed-value');
    }

    public function test_an_empty_password_hash_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Account::register(EmailAddress::from('user@example.com'), '');
    }

    public function test_id_can_only_be_assigned_once(): void
    {
        $account = Account::register(EmailAddress::from('user@example.com'), 'a-hashed-value');
        $account->assignId('1');

        $this->assertSame('1', $account->id());

        $this->expectException(LogicException::class);
        $account->assignId('2');
    }

    public function test_reconstitute_from_storage_rebuilds_an_account_with_its_id_already_set(): void
    {
        $account = Account::reconstituteFromStorage('42', EmailAddress::from('user@example.com'), 'a-hashed-value');

        $this->assertSame('42', $account->id());
        $this->assertSame('user@example.com', $account->email()->value());
        $this->assertSame('a-hashed-value', $account->passwordHash());
    }

    public function test_reconstitute_from_storage_also_normalizes_email_to_lowercase(): void
    {
        // Defensive, not expected in practice — findByEmail() already
        // normalizes before querying, so stored rows should already be
        // lowercase — but the domain class itself should never trust a
        // caller not to violate that invariant.
        $account = Account::reconstituteFromStorage('42', EmailAddress::from('Foo@Example.com'), 'a-hashed-value');

        $this->assertSame('foo@example.com', $account->email()->value());
    }

    public function test_changing_the_email_keeps_the_id_and_verifies_the_new_address_from_that_time(): void
    {
        $account = Account::reconstituteFromStorage('42', EmailAddress::from('old@example.com'), 'hash');
        $at = new DateTimeImmutable('2026-12-18 10:00:00');

        $this->assertFalse($account->verificationChanged());

        $account->changeEmail(EmailAddress::from(' New@Example.com '), $at);

        $this->assertSame('42', $account->id());
        $this->assertSame('new@example.com', $account->email()->value());
        $this->assertSame($at, $account->emailVerifiedAt());
        $this->assertTrue($account->verificationChanged());
    }

    public function test_changing_the_password_hash_replaces_it_and_refuses_an_empty_one(): void
    {
        $account = Account::register(EmailAddress::from('user@example.com'), 'old-hash');

        $account->changePasswordHash('new-hash');
        $this->assertSame('new-hash', $account->passwordHash());

        $this->expectException(InvalidArgumentException::class);
        $account->changePasswordHash('');
    }

    public function test_the_first_verification_sets_the_time_and_a_later_one_never_moves_it(): void
    {
        $first = new DateTimeImmutable('2026-01-01 00:00:00');
        $account = Account::reconstituteFromStorage('1', EmailAddress::from('user@example.com'), 'hash');

        $this->assertTrue($account->verifyEmail($first));
        $this->assertFalse($account->verifyEmail(new DateTimeImmutable('2026-06-01 00:00:00')));
        $this->assertSame($first, $account->emailVerifiedAt());

        $verified = Account::reconstituteFromStorage('2', EmailAddress::from('b@example.com'), 'hash', $first);
        $this->assertFalse($verified->verifyEmail(new DateTimeImmutable('2027-01-01 00:00:00')));
        $this->assertFalse($verified->verificationChanged(), 'a stored verification time is not a change');
    }
}
