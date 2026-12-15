<?php

namespace App\Services\Staff;

use App\Rules\PasswordRule;
use App\Security\Lockout\OwnPasswordLockout;
use App\Services\ActivityLogger;
use App\Services\PanelStaffActor;
use App\Services\StaffPermissionPolicy;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Exceptions\CannotModifySystemRoleException;
use EasyCo\Staff\Exceptions\StaffEmailAlreadyRegisteredException;
use EasyCo\Staff\Persistence\Eloquent\RoleModel;
use EasyCo\Staff\Role;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;

/**
 * SEC-5c: THE door for every write of a staff member or a role (validation-architecture.md §3.3). The panel's pages, the console command and anything
 * that comes later call this class; StaffRepository / RoleRepository saves and the aggregates' mutators are called from nowhere else
 * (StaffWriteDoorTest). The rights are checked HERE, from the acting staff member the panel is logged in as (StaffPermissionPolicy, fail closed:
 * no acting staff member is a refusal), so a caller that skips the form's visibility rules gets the same answer.
 *
 *  1. A role may be given, or created or edited, only when its permissions are a subset of the actor's own. Another staff member may be changed
 *     (role, password, active flag) only when THEIR current role's permissions are a subset of the actor's. Administrator holds every permission.
 *  2. An actor may not change their own role, nor deactivate themselves. Their own password stays allowed.
 *  3. A change that would leave no ACTIVE holder of the Administrator system role is refused. The check runs in the same transaction as the write,
 *     after a row lock on the active administrators (StaffRepository::lockActiveWithRole()): every change that takes an administrator away takes
 *     that lock first, so two of them run one after the other, and the second counts what the first left. A plain FOR UPDATE is enough here
 *     (RepeatableRead::transaction is not needed): what has to be kept apart are updates of rows that exist, and a row lock holds those; a new
 *     administrator being inserted can only raise the count.
 *
 * STAFF-2: every active staff member may change their OWN password (changeOwnPassword(): no STAFF_MANAGE needed; the current password is checked, the
 * wrong ones are counted by OwnPasswordLockout). A password set on a staff member's row, by themself or by another person, ends every other session of
 * that member: the panel's AuthenticateSession compares the password hash kept in each session with the stored one, so a session that holds the old hash
 * is logged out on its next request; the acting session keeps the new hash and gets a new session id.
 *
 * Every successful change is written to the activity log (ActivityLogger, entity types `staff` and `role`, no password and no hash in any entry). A
 * refused change writes nothing.
 *
 * The console command creates the first administrator as the SYSTEM actor (createAdministratorAsSystem()): no rights check, because there is no
 * panel user; the email rules still apply. Name and email of an existing staff member have no mutator in the domain, so they are not changed here.
 * Nothing is deleted: Staff and Role have no delete operation.
 */
final class StaffAdministration
{
    public function __construct(
        private readonly StaffRepository $staff,
        private readonly RoleRepository $roles,
        private readonly PasswordHasher $hasher,
        private readonly PanelStaffActor $panelActor,
        private readonly StaffPermissionPolicy $policy,
        private readonly ActivityLogger $journal,
        private readonly OwnPasswordLockout $ownPasswordLockout,
    ) {
    }

    // ---- what the forms may offer (convenience: the writes below check again) ----------------------------------------------------------

    /** @return list<Permission> the permissions of the acting staff member; empty without one */
    public function actorPermissions(): array
    {
        $actor = $this->currentActor();

        return $actor !== null ? $actor->role()->permissions() : [];
    }

    /** @return list<string> the ids of the roles the acting staff member could give (their permissions are a subset of the actor's own); empty without an actor */
    public function assignableRoleIds(): array
    {
        $own = array_map(static fn (Permission $permission): string => $permission->value, $this->actorPermissions());

        return RoleModel::query()->orderBy('id')->get()
            ->filter(static fn (RoleModel $role): bool => array_diff($role->permissions, $own) === [])
            ->map(static fn (RoleModel $role): string => (string) $role->id)
            ->values()->all();
    }

    /** Whether the acting staff member could give this role (its permissions are a subset of theirs). */
    public function mayAssign(Role $role): bool
    {
        return $this->isSubset($role->permissions(), $this->actorPermissions());
    }

    /** Whether the acting staff member may change this staff member at all: themself, or someone whose current role is not stronger. */
    public function mayChange(string $staffId): bool
    {
        $actor = $this->currentActor();
        $target = $this->staff->findById($staffId);

        if ($actor === null || $target === null) {
            return false;
        }

        return $actor->id() === $target->id() || $this->isSubset($target->role()->permissions(), $actor->role()->permissions());
    }

    public function isSelf(string $staffId): bool
    {
        return $this->currentActor()?->id() === $staffId;
    }

    public function emailIsTaken(string $email): bool
    {
        return $this->staff->findByEmail($email) !== null;
    }

    // ---- staff ---------------------------------------------------------------------------------------------------------------------------

    /** @throws StaffAdministrationRefused */
    public function createStaff(string $email, string $name, string $password, string $roleId): Staff
    {
        $actor = $this->actor();
        $role = $this->roles->findById($roleId) ?? throw new StaffAdministrationRefused(StaffAdministrationRefused::ROLE_NOT_FOUND, 'role_id');

        if (! $this->isSubset($role->permissions(), $actor->role()->permissions())) {
            throw new StaffAdministrationRefused(StaffAdministrationRefused::ROLE_TOO_STRONG, 'role_id');
        }

        return $this->createWithRole($email, $name, $password, $role);
    }

    /** The first administrator, made by the console command: no acting staff member, so no rights check; the email rules apply. @throws StaffAdministrationRefused */
    public function createAdministratorAsSystem(string $email, string $name, string $password): Staff
    {
        $role = $this->roles->findSystemRoleByName(StaffSystemRolesSeeder::ADMINISTRATOR)
            ?? throw new StaffAdministrationRefused(StaffAdministrationRefused::ADMINISTRATOR_ROLE_MISSING);

        return $this->createWithRole($email, $name, $password, $role);
    }

    /**
     * Role, password and active flag of an existing staff member; a null argument is «unchanged», a value equal to the stored one is no change.
     *
     * @throws StaffAdministrationRefused
     */
    public function updateStaff(string $staffId, ?string $roleId = null, ?string $password = null, ?bool $isActive = null): Staff
    {
        return DB::transaction(function () use ($staffId, $roleId, $password, $isActive): Staff {
            $actor = $this->actor();
            $administrator = $this->roles->findSystemRoleByName(StaffSystemRolesSeeder::ADMINISTRATOR);

            // the lock order is always the same (active administrators by id, then the target), so two changes cannot wait on each other
            $administrators = $administrator !== null ? $this->staff->lockActiveWithRole((string) $administrator->id()) : [];
            $target = $this->staff->findByIdForUpdate($staffId) ?? throw new StaffAdministrationRefused(StaffAdministrationRefused::STAFF_NOT_FOUND);
            $self = $actor->id() === $target->id();
            $oldRoleName = $target->role()->name();
            $actorPermissions = $actor->role()->permissions();
            $password = $password === '' ? null : $password;

            $newRole = null;

            if ($roleId !== null && $roleId !== $target->role()->id()) {
                if ($self) {
                    throw new StaffAdministrationRefused(StaffAdministrationRefused::OWN_ROLE, 'role_id');
                }

                $newRole = $this->roles->findById($roleId) ?? throw new StaffAdministrationRefused(StaffAdministrationRefused::ROLE_NOT_FOUND, 'role_id');

                if (! $this->isSubset($newRole->permissions(), $actorPermissions)) {
                    throw new StaffAdministrationRefused(StaffAdministrationRefused::ROLE_TOO_STRONG, 'role_id');
                }
            }

            $deactivating = $isActive === false && $target->isActive();
            $reactivating = $isActive === true && ! $target->isActive();

            if ($deactivating && $self) {
                throw new StaffAdministrationRefused(StaffAdministrationRefused::OWN_DEACTIVATE, 'is_active');
            }

            if ($newRole === null && $password === null && ! $deactivating && ! $reactivating) {
                return $target; // nothing to change
            }

            if (! $self && ! $this->isSubset($target->role()->permissions(), $actorPermissions)) {
                throw new StaffAdministrationRefused(StaffAdministrationRefused::TARGET_TOO_STRONG, $password !== null ? 'password' : ($newRole !== null ? 'role_id' : 'is_active'));
            }

            $leavesAdministrators = $administrator !== null && $target->isActive() && $target->role()->id() === $administrator->id()
                && ($deactivating || ($newRole !== null && $newRole->id() !== $administrator->id()));

            if ($leavesAdministrators && count($administrators) <= 1) {
                throw new StaffAdministrationRefused(StaffAdministrationRefused::LAST_ADMINISTRATOR, $deactivating ? 'is_active' : 'role_id');
            }

            if ($newRole !== null) {
                $target->changeRole($newRole);
            }

            if ($password !== null) {
                $target->changePasswordHash($this->hasher->hash($password));
            }

            if ($deactivating) {
                $target->deactivate();
            } elseif ($reactivating) {
                $target->reactivate();
            }

            $this->staff->save($target);

            $id = (string) $target->id();

            if ($newRole !== null) {
                $this->journal->logFieldChanged('staff', $id, 'role', $oldRoleName, $newRole->name());
            }

            if ($password !== null) {
                $this->journal->logFieldChanged('staff', $id, 'password', null, $self ? 'changed_by_self' : 'changed_by_other');

                if ($self) {
                    $this->keepCurrentSession($target->passwordHash());
                }
            }

            if ($deactivating || $reactivating) {
                $this->journal->logFieldChanged('staff', $id, 'state', $deactivating ? 'active' : 'inactive', $deactivating ? 'inactive' : 'active');
            }

            return $target;
        });
    }

    /**
     * STAFF-2: the signed-in staff member changes their OWN password. No STAFF_MANAGE is needed: every active staff member may. A wrong current password
     * is a field error on `current_password` and is counted (OwnPasswordLockout: 5 wrong ones start a lock of 5 min, 30 min, then 24 h; while locked the
     * password is not even looked at). The new password must pass the staff password policy (PasswordRule::staff()) and differ from the current one.
     * Afterwards the other sessions of this member end (see the class docblock) and the current session gets a new id.
     *
     * @throws StaffAdministrationRefused
     */
    public function changeOwnPassword(#[\SensitiveParameter] string $current, #[\SensitiveParameter] string $new): void
    {
        $model = $this->panelActor->current();
        $actor = $model !== null ? $this->staff->findById((string) $model->getAuthIdentifier()) : null;

        if ($actor === null || ! $actor->isActive()) {
            throw new StaffAdministrationRefused(StaffAdministrationRefused::NO_ACTOR);
        }

        $id = (string) $actor->id();

        if ($this->ownPasswordLockout->lockedFor($id, OwnPasswordLockout::ANY_ADDRESS) > 0) {
            throw new StaffAdministrationRefused(StaffAdministrationRefused::TOO_MANY_ATTEMPTS, 'current_password');
        }

        // counted here, outside the transaction below: a cache that lives in the database would lose the count with a rolled-back write
        if (! $this->hasher->verify($current, $actor->passwordHash())) {
            $this->ownPasswordLockout->recordFailure($id, OwnPasswordLockout::ANY_ADDRESS);

            throw new StaffAdministrationRefused(StaffAdministrationRefused::WRONG_CURRENT_PASSWORD, 'current_password');
        }

        $problem = PasswordRule::staff($actor->email())->message($new);

        if ($problem !== null) {
            throw new StaffAdministrationRefused(StaffAdministrationRefused::PASSWORD_POLICY, 'new_password', $problem);
        }

        if ($this->hasher->verify($new, $actor->passwordHash())) {
            throw new StaffAdministrationRefused(StaffAdministrationRefused::PASSWORD_UNCHANGED, 'new_password');
        }

        $newHash = DB::transaction(function () use ($id, $current, $new): string {
            $locked = $this->staff->findByIdForUpdate($id);

            if ($locked === null || ! $locked->isActive()) {
                throw new StaffAdministrationRefused(StaffAdministrationRefused::NO_ACTOR);
            }

            // the row may have changed since the first read: the current password is checked against what is stored now
            if (! $this->hasher->verify($current, $locked->passwordHash())) {
                throw new StaffAdministrationRefused(StaffAdministrationRefused::WRONG_CURRENT_PASSWORD, 'current_password');
            }

            $locked->changePasswordHash($this->hasher->hash($new));
            $this->staff->save($locked);
            $this->journal->logFieldChanged('staff', $id, 'password', null, 'changed_by_self');

            return $locked->passwordHash();
        });

        $this->ownPasswordLockout->recordSuccess($id, OwnPasswordLockout::ANY_ADDRESS);
        $this->keepCurrentSession($newHash);
    }

    // ---- roles ---------------------------------------------------------------------------------------------------------------------------

    /**
     * @param  list<string>  $permissions Permission values
     *
     * @throws StaffAdministrationRefused
     */
    public function createRole(string $name, array $permissions): Role
    {
        $actor = $this->actor();
        $granted = $this->permissionsFrom($permissions);

        if (! $this->isSubset($granted, $actor->role()->permissions())) {
            throw new StaffAdministrationRefused(StaffAdministrationRefused::PERMISSION_TOO_STRONG, 'permissions');
        }

        $role = Role::create($name, $granted);
        $this->roles->save($role);

        $this->journal->logCreatedWith('role', (string) $role->id(), 'permissions', $this->permissionList($granted));

        return $role;
    }

    /**
     * A role is edited only when what it grants now AND what it will grant are both within the actor's own permissions.
     *
     * @param  list<string>  $permissions Permission values
     *
     * @throws StaffAdministrationRefused
     */
    public function updateRole(string $roleId, string $name, array $permissions): Role
    {
        $actor = $this->actor();
        $role = $this->roles->findById($roleId) ?? throw new StaffAdministrationRefused(StaffAdministrationRefused::ROLE_NOT_FOUND);

        if ($role->isSystem()) {
            throw new StaffAdministrationRefused(StaffAdministrationRefused::SYSTEM_ROLE, 'name');
        }

        $granted = $this->permissionsFrom($permissions);
        $actorPermissions = $actor->role()->permissions();

        if (! $this->isSubset($role->permissions(), $actorPermissions) || ! $this->isSubset($granted, $actorPermissions)) {
            throw new StaffAdministrationRefused(StaffAdministrationRefused::PERMISSION_TOO_STRONG, 'permissions');
        }

        $oldName = $role->name();
        $oldPermissions = array_map(static fn (Permission $permission): string => $permission->value, $role->permissions());

        try {
            $role->rename($name);
            $role->updatePermissions($granted);
        } catch (CannotModifySystemRoleException) {
            throw new StaffAdministrationRefused(StaffAdministrationRefused::SYSTEM_ROLE, 'name');
        }

        $this->roles->save($role);

        $id = (string) $role->id();
        $newPermissions = array_map(static fn (Permission $permission): string => $permission->value, $granted);
        $added = array_values(array_diff($newPermissions, $oldPermissions));
        $removed = array_values(array_diff($oldPermissions, $newPermissions));

        if ($role->name() !== $oldName) {
            $this->journal->logFieldChanged('role', $id, 'name', $oldName, $role->name());
        }

        if ($added !== []) {
            $this->journal->logFieldChanged('role', $id, 'permissions_added', null, implode(', ', $this->sorted($added)));
        }

        if ($removed !== []) {
            $this->journal->logFieldChanged('role', $id, 'permissions_removed', implode(', ', $this->sorted($removed)), null);
        }

        return $role;
    }

    // ---- the checks ----------------------------------------------------------------------------------------------------------------------

    /** The acting staff member, freshly read, who must still be active and hold STAFF_MANAGE. Fail closed: none is a refusal. @throws StaffAdministrationRefused */
    private function actor(): Staff
    {
        $actor = $this->policy->may(Permission::STAFF_MANAGE) ? $this->currentActor() : null;

        if ($actor === null || ! $actor->can(Permission::STAFF_MANAGE)) {
            throw new StaffAdministrationRefused(StaffAdministrationRefused::NO_PERMISSION);
        }

        return $actor;
    }

    private function currentActor(): ?Staff
    {
        $model = $this->panelActor->current();

        return $model !== null ? $this->staff->findById((string) $model->getAuthIdentifier()) : null;
    }

    /** @throws StaffAdministrationRefused */
    private function createWithRole(string $email, string $name, string $password, Role $role): Staff
    {
        if ($this->emailIsTaken($email)) {
            throw new StaffAdministrationRefused(StaffAdministrationRefused::EMAIL_TAKEN, 'email');
        }

        $staff = Staff::create($email, $this->hasher->hash($password), $name, $role);

        try {
            $this->staff->save($staff);
        } catch (StaffEmailAlreadyRegisteredException) {
            throw new StaffAdministrationRefused(StaffAdministrationRefused::EMAIL_TAKEN, 'email');
        }

        $this->journal->logCreatedWith('staff', (string) $staff->id(), 'role', $role->name());

        return $staff;
    }

    /**
     * The acting session after the acting staff member's own password changed. AuthenticateSession compares the password hash it keeps in the session with
     * the stored one and logs a session out when they differ, so every OTHER session (they hold the old hash) ends on its next request; this one must
     * hold the new hash, in the session AND in the guard's user model (AuthenticateSession writes the model's hash back at the end of the request), and
     * gets a new session id.
     */
    private function keepCurrentSession(string $newHash): void
    {
        $model = $this->panelActor->current();

        if ($model !== null) {
            $model->setAttribute('password', $newHash);
            $model->syncOriginalAttribute('password');
        }

        // The session of the request: the store the container holds (StartSession starts that one). It keeps a password hash for this guard once a staff member
        // is signed in through a browser (AuthenticateSession puts it there at the end of every request); a console or queue caller has none: nothing to keep.
        $session = app('session.store');
        $key = 'password_hash_'.Filament::getAuthGuard();
        $guard = Filament::auth();

        if (! $session->has($key) || ! method_exists($guard, 'hashPasswordForCookie')) {
            return;
        }

        $session->put($key, $guard->hashPasswordForCookie($newHash));
        $session->regenerate();
    }

    /**
     * @param  list<string>  $values
     * @return list<Permission>
     *
     * @throws StaffAdministrationRefused
     */
    private function permissionsFrom(array $values): array
    {
        return array_map(
            static fn (string $value): Permission => Permission::tryFrom($value) ?? throw new StaffAdministrationRefused(StaffAdministrationRefused::PERMISSION_UNKNOWN, 'permissions'),
            array_values(array_unique($values)),
        );
    }

    /** @param  list<Permission>  $permissions */
    private function permissionList(array $permissions): string
    {
        return implode(', ', $this->sorted(array_map(static fn (Permission $permission): string => $permission->value, $permissions)));
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * @param  list<Permission>  $permissions
     * @param  list<Permission>  $of
     */
    private function isSubset(array $permissions, array $of): bool
    {
        foreach ($permissions as $permission) {
            if (! in_array($permission, $of, true)) {
                return false;
            }
        }

        return true;
    }
}
