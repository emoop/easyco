<?php

namespace EasyCo\Account;

use DateTimeImmutable;
use EasyCo\Values\EmailAddress;
use InvalidArgumentException;
use LogicException;

/**
 * The Account entity — a storefront customer's identity: email +
 * password hash only (see account-domain-design.md §4 for the
 * confirmed V1 scope). Deliberately minimal, mirroring
 * EasyCo\OperationalSales\Client's shape: a private-by-convention
 * constructor reached only via the two static factories below.
 *
 * The domain layer never sees or validates a plaintext password —
 * only the already-hashed string. Hashing happens one layer up, via
 * Contracts\PasswordHasher, before this class is ever constructed;
 * see account-domain-design.md §3 for why that split exists.
 *
 * The email is an EasyCo\Values\EmailAddress (VAL-3): the one place an address is trimmed, lower-cased and validated. Every change to an
 * account row (registration, an email change, a password change or reset, the first verification) is a method of this class saved through
 * the repository (SEC-ACC): nothing outside the Persistence folder writes the account model.
 */
final class Account
{
    /** true once changeEmail() / verifyEmail() set the verification time: the repository writes `email_verified_at` only then */
    private bool $verificationChanged = false;

    public function __construct(
        private ?string $id,
        private EmailAddress $email,
        private string $passwordHash,
        private ?DateTimeImmutable $emailVerifiedAt = null,
    ) {
        self::assertValidPasswordHash($passwordHash);
    }

    public static function register(EmailAddress $email, string $passwordHash): self
    {
        return new self(id: null, email: $email, passwordHash: $passwordHash);
    }

    /**
     * Reconstitutes an Account exactly as it exists in storage.
     *
     * PERSISTENCE-LAYER ONLY — trusts the caller (a repository) that
     * the given data is already-valid data read back from storage.
     * This method is not a business operation and application code
     * must never call it directly; only a repository implementation
     * reconstructing this entity from an already-validated row should
     * call it.
     */
    public static function reconstituteFromStorage(string $id, EmailAddress $email, string $passwordHash, ?DateTimeImmutable $emailVerifiedAt = null): self
    {
        return new self(id: $id, email: $email, passwordHash: $passwordHash, emailVerifiedAt: $emailVerifiedAt);
    }

    public function id(): ?string
    {
        return $this->id;
    }

    public function assignId(string $id): void
    {
        if ($this->id !== null) {
            throw new LogicException('Account already has an id; assignId() is a one-time operation.');
        }

        $this->id = $id;
    }

    public function email(): EmailAddress
    {
        return $this->email;
    }

    public function passwordHash(): string
    {
        return $this->passwordHash;
    }

    public function emailVerifiedAt(): ?DateTimeImmutable
    {
        return $this->emailVerifiedAt;
    }

    public function verificationChanged(): bool
    {
        return $this->verificationChanged;
    }

    /** An email change that the owner confirmed through the signed link: the new address is proven, so it is verified from `$at`. */
    public function changeEmail(EmailAddress $new, DateTimeImmutable $at): void
    {
        $this->email = $new;
        $this->emailVerifiedAt = $at;
        $this->verificationChanged = true;
    }

    /** The already-hashed password (hashing is the caller's job, see the class comment). */
    public function changePasswordHash(string $passwordHash): void
    {
        self::assertValidPasswordHash($passwordHash);

        $this->passwordHash = $passwordHash;
    }

    /** The first proof of the mailbox (a reset link works as one): sets the time once, never moves an earlier one. Returns true when it was the first. */
    public function verifyEmail(DateTimeImmutable $at): bool
    {
        if ($this->emailVerifiedAt !== null) {
            return false;
        }

        $this->emailVerifiedAt = $at;
        $this->verificationChanged = true;

        return true;
    }

    private static function assertValidPasswordHash(string $passwordHash): void
    {
        if ($passwordHash === '') {
            throw new InvalidArgumentException('Account passwordHash must not be empty.');
        }
    }
}
