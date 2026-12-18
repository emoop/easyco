<?php

namespace Tests\Feature;

use EasyCo\Account\Account;
use EasyCo\Account\Contracts\AccountRepository;
use EasyCo\Account\Exceptions\EmailAlreadyRegisteredException;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EloquentAccountRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private function repository(): AccountRepository
    {
        return app(AccountRepository::class);
    }

    public function test_the_real_email_column_has_a_unique_constraint(): void
    {
        // Confirms the actual constraint this repository's collision
        // detection depends on — not just trusting the migration file
        // (CLAUDE.md rule 2/project convention).
        $createTable = DB::select('SHOW CREATE TABLE accounts')[0]->{'Create Table'};

        $this->assertStringContainsString('UNIQUE KEY `accounts_email_unique`', $createTable);
    }

    public function test_save_insert_then_find_by_id_round_trips(): void
    {
        $account = Account::register(\EasyCo\Values\EmailAddress::from('user@example.com'), 'a-hashed-value');

        $this->repository()->save($account);

        $this->assertNotNull($account->id());

        $reloaded = $this->repository()->findById($account->id());

        $this->assertNotNull($reloaded);
        $this->assertSame($account->id(), $reloaded->id());
        $this->assertSame('user@example.com', $reloaded->email()->value());
        $this->assertSame('a-hashed-value', $reloaded->passwordHash());
    }

    public function test_find_by_email_round_trips_and_is_case_insensitive(): void
    {
        $account = Account::register(\EasyCo\Values\EmailAddress::from('User@Example.com'), 'a-hashed-value');
        $this->repository()->save($account);

        $found = $this->repository()->findByEmail(\EasyCo\Values\EmailAddress::from(' USER@EXAMPLE.COM '));

        $this->assertNotNull($found);
        $this->assertSame($account->id(), $found->id());
        $this->assertSame('user@example.com', $found->email()->value());
    }

    public function test_find_by_id_for_a_nonexistent_id_returns_null(): void
    {
        $this->assertNull($this->repository()->findById('999999'));
    }

    public function test_find_by_email_for_a_nonexistent_email_returns_null(): void
    {
        $this->assertNull($this->repository()->findByEmail(\EasyCo\Values\EmailAddress::from('nobody@example.com')));
    }

    public function test_saving_a_duplicate_email_throws_and_persists_no_duplicate_row(): void
    {
        $first = Account::register(\EasyCo\Values\EmailAddress::from('user@example.com'), 'hash-one');
        $this->repository()->save($first);

        $second = Account::register(\EasyCo\Values\EmailAddress::from('USER@EXAMPLE.COM'), 'hash-two');

        $this->expectException(EmailAlreadyRegisteredException::class);

        try {
            $this->repository()->save($second);
        } finally {
            $this->assertSame(1, AccountModel::count());
        }
    }

    /** SEC-ACC: an email change through the domain writes the address and the verification time, and nothing else of the row. */
    public function test_an_email_change_through_the_domain_writes_the_address_and_the_verification_time_only(): void
    {
        $account = Account::register(\EasyCo\Values\EmailAddress::from('old@example.com'), 'a-hashed-value');
        $this->repository()->save($account);
        AccountModel::query()->whereKey($account->id())->update(['session_version' => 7, 'remember_token' => 'keep-me']);

        $domain = $this->repository()->findById((string) $account->id());
        $domain->changeEmail(\EasyCo\Values\EmailAddress::from(' New@Example.com '), new \DateTimeImmutable('2026-12-18 10:00:00'));
        $this->repository()->save($domain);

        $row = AccountModel::query()->findOrFail($account->id());
        $this->assertSame('new@example.com', $row->email);
        $this->assertSame('2026-12-18 10:00:00', $row->email_verified_at->format('Y-m-d H:i:s'));
        $this->assertSame('a-hashed-value', $row->password);
        $this->assertSame([7, 'keep-me'], [(int) $row->session_version, $row->remember_token], 'the session version and the remember token are the session door\'s, not written here');
    }

    public function test_an_email_change_to_a_taken_address_throws_and_changes_nothing(): void
    {
        $this->repository()->save(Account::register(\EasyCo\Values\EmailAddress::from('taken@example.com'), 'hash-one'));
        $mine = Account::register(\EasyCo\Values\EmailAddress::from('mine@example.com'), 'hash-two');
        $this->repository()->save($mine);

        $domain = $this->repository()->findById((string) $mine->id());
        $domain->changeEmail(\EasyCo\Values\EmailAddress::from('TAKEN@example.com'), new \DateTimeImmutable());

        try {
            $this->repository()->save($domain);
            $this->fail('the address is taken');
        } catch (EmailAlreadyRegisteredException) {
            $this->assertSame('mine@example.com', AccountModel::query()->findOrFail($mine->id())->email);
        }
    }

    public function test_a_password_change_through_the_domain_writes_the_hash_and_leaves_the_verification_time_alone(): void
    {
        $account = Account::register(\EasyCo\Values\EmailAddress::from('user@example.com'), 'old-hash');
        $this->repository()->save($account);

        // the entity was loaded while the account was unverified; the owner verifies meanwhile; the password save must not undo that
        $stale = $this->repository()->findById((string) $account->id());
        AccountModel::query()->whereKey($account->id())->update(['email_verified_at' => '2026-12-01 09:00:00']);

        $stale->changePasswordHash('new-hash');
        $this->repository()->save($stale);

        $row = AccountModel::query()->findOrFail($account->id());
        $this->assertSame('new-hash', $row->password);
        $this->assertSame('2026-12-01 09:00:00', $row->email_verified_at->format('Y-m-d H:i:s'));
    }

    public function test_the_first_verification_through_the_domain_is_written_once(): void
    {
        $account = Account::register(\EasyCo\Values\EmailAddress::from('user@example.com'), 'a-hashed-value');
        $this->repository()->save($account);

        $domain = $this->repository()->findById((string) $account->id());
        $this->assertTrue($domain->verifyEmail(new \DateTimeImmutable('2026-12-02 08:00:00')));
        $this->repository()->save($domain);

        $again = $this->repository()->findById((string) $account->id());
        $this->assertSame('2026-12-02 08:00:00', $again->emailVerifiedAt()->format('Y-m-d H:i:s'));
        $this->assertFalse($again->verifyEmail(new \DateTimeImmutable('2027-01-01 00:00:00')));
    }
}
