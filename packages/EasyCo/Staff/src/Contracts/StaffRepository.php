<?php

namespace EasyCo\Staff\Contracts;

use EasyCo\Staff\Exceptions\StaffEmailAlreadyRegisteredException;
use EasyCo\Staff\Staff;

interface StaffRepository
{
    /**
     * @throws StaffEmailAlreadyRegisteredException On a UNIQUE(email)
     *   collision — never let a raw QueryException escape.
     */
    public function save(Staff $staff): void;

    public function findById(string $id): ?Staff;

    /** Queries by the normal form of $email (EmailAddress::normalise: trimmed, lower-case). */
    public function findByEmail(string $email): ?Staff;

    /**
     * True if at least one Staff row exists — including soft-deleted
     * ones (query withTrashed()). Used only by the
     * staff:create-administrator bootstrap command's chicken-and-egg
     * guard (staff-access-domain-design.md §8): if the system has ever
     * had a Staff member, it has already been bootstrapped once. (This
     * means a soft-deleted sole administrator will require --force to
     * bootstrap a replacement — a deliberate, recoverable trade-off,
     * not a bug.)
     */
    public function any(): bool;

    /**
     * Count of Staff rows where isActive() is true (soft-deleted rows
     * excluded — the normal query scope, unlike any()). Used only by the
     * admin panel's Staff Edit page to guard against deactivating the
     * last active staff member, per staff-access-domain-design.md §12.2's
     * own "deliberately not solved here... left for admin-panel-design.md's
     * implementation to decide" — this is that decision, made at the
     * app/Filament layer, not the domain layer, since Staff itself has no
     * visibility into other Staff records (same reasoning already
     * established for any()).
     */
    public function countActive(): int;

    /**
     * SEC-5c: the ids of the ACTIVE (not deactivated, not deleted) staff holding $roleId, read with a row lock, ordered by id. Only inside a transaction:
     * the lock lives until it ends. A change that takes a holder of the role away (a demotion, a deactivation) takes this lock first, so two such changes
     * run one after the other and the second one counts what the first left.
     *
     * @return list<string>
     */
    public function lockActiveWithRole(string $roleId): array;

    /** SEC-5c: like findById(), the row read with a lock (inside a transaction), so the change that follows is made on what is stored now. */
    public function findByIdForUpdate(string $id): ?Staff;
}
