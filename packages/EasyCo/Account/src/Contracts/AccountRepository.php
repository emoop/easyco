<?php

namespace EasyCo\Account\Contracts;

use EasyCo\Account\Account;
use EasyCo\Values\EmailAddress;

interface AccountRepository
{
    /**
     * Insert or update (an existing account: its email, its password hash and,
     * only when the entity changed it, `email_verified_at`). Implementations must throw
     * EasyCo\Account\Exceptions\EmailAlreadyRegisteredException on an
     * email UNIQUE-constraint collision, never let a raw QueryException
     * escape (account-domain-design.md §5).
     */
    public function save(Account $account): void;

    public function findById(string $id): ?Account;

    /**
     * Queries by the normal form of the EmailAddress (trimmed, lower-case),
     * the same form Account keeps, so a lookup typed in any casing finds
     * the same row.
     */
    public function findByEmail(EmailAddress $email): ?Account;
}
