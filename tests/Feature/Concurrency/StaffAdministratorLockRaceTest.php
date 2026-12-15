<?php

namespace Tests\Feature\Concurrency;

use App\Filament\StaffPanelUser;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffAdministrationRefused;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Role;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RacesTwoSessions;
use Tests\TestCase;

/**
 * SEC-5c rule 3 under concurrency: StaffAdministration takes a row lock on the ACTIVE administrators (StaffRepository::lockActiveWithRole())
 * before it counts them, in the transaction that writes. So two changes that each take an administrator away cannot both pass the count.
 *
 * Deterministic, two real sessions (see RacesTwoSessions): session A takes the lock the writer takes and holds it; session B starts its
 * change and must stop at that lock, having written nothing (InnoDB lock wait timeout, 1 second on B, error 1205). A then makes its own change
 * and commits; B's change, made again, finds what A left. Exactly one of the two succeeds and an active administrator remains.
 *
 * MySQL / MariaDB only (RacesTwoSessions skips elsewhere, by name).
 */
class StaffAdministratorLockRaceTest extends TestCase
{
    use RacesTwoSessions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRace();
    }

    protected function tearDown(): void
    {
        $this->tearDownRace();
        parent::tearDown();
        $this->assertRaceLeftDatabaseClean();
    }

    private function adminRole(): Role
    {
        $roles = app(RoleRepository::class);

        if ($roles->findSystemRoleByName('Administrator') === null) {
            app(StaffSystemRolesSeeder::class)->run($roles);
        }

        return $roles->findSystemRoleByName('Administrator');
    }

    private function staff(string $email, Role $role): StaffPanelUser
    {
        $staff = Staff::create($email, app(PasswordHasher::class)->hash('original-password'), ucfirst(strstr($email, '@', true)), $role);
        app(StaffRepository::class)->save($staff);

        return StaffPanelUser::find($staff->id());
    }

    private function actAsPerson(StaffPanelUser $user): void
    {
        $this->app->forgetScopedInstances();
        $this->actingAs($user, 'staff');
    }

    private function isActive(StaffPanelUser $user): bool
    {
        return app(StaffRepository::class)->findById((string) $user->id)->isActive();
    }

    /**
     * Session A is in the middle of changing $targetOfA: it holds that ONE row (the target's own lock), as the writer does before it counts. B makes its change of
     * ANOTHER administrator and must still stop: its count needs the whole set of active administrators, which includes A's row. Without the lock on the set, B would
     * lock only its own target, pass the count and commit.
     */
    private function holdTargetOnAThenLetBWait(StaffPanelUser $targetOfA, callable $changeOnB): void
    {
        DB::beginTransaction();
        app(StaffRepository::class)->findByIdForUpdate((string) $targetOfA->id);
        DB::connection($this->otherSession)->statement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $this->committedOnB($changeOnB);
            $this->fail('the change went past the lock on the active administrators.');
        } catch (QueryException|DeadlockException $exception) {
            // a timeout inside DB::transaction() reaches the caller as a DeadlockException, a bare statement as a QueryException
            $this->assertStringContainsString('1205 Lock wait timeout', $exception->getMessage(), 'InnoDB lock wait timeout: the change was waiting on the administrators\' lock');
        }
    }

    public function test_two_administrators_deactivating_each_other_at_once_leave_one_active(): void
    {
        $role = $this->adminRole();
        $x = $this->staff('x@example.com', $role);
        $y = $this->staff('y@example.com', $role);

        // A is changing Y; B: Y deactivates X — stops at the lock on the administrators, nothing written
        $this->actAsPerson($y);
        $this->holdTargetOnAThenLetBWait($y, fn () => app(StaffAdministration::class)->updateStaff((string) $x->id, isActive: false));
        $this->assertTrue($this->isActive($x), 'B wrote nothing');

        // A: X deactivates Y and commits
        $this->actAsPerson($x);
        app(StaffAdministration::class)->updateStaff((string) $y->id, isActive: false);
        DB::commit();

        // B again: Y is no longer an active administrator, so the change is refused and X stays
        $this->actAsPerson($y);

        try {
            $this->committedOnB(fn () => app(StaffAdministration::class)->updateStaff((string) $x->id, isActive: false));
            $this->fail('both administrators were deactivated.');
        } catch (StaffAdministrationRefused $refusal) {
            $this->assertSame(StaffAdministrationRefused::NO_PERMISSION, $refusal->reason);
        }

        $this->assertTrue($this->isActive($x));
        $this->assertFalse($this->isActive($y));
    }

    public function test_the_count_after_the_lock_keeps_the_last_administrator_for_a_third_party(): void
    {
        $role = $this->adminRole();
        $x = $this->staff('x@example.com', $role);
        $y = $this->staff('y@example.com', $role);
        $everything = Role::create('Everything', Permission::cases());
        app(RoleRepository::class)->save($everything);
        $c = $this->staff('c@example.com', $everything);

        // A is changing X; B: C deactivates Y — stops at the lock on the administrators
        $this->actAsPerson($c);
        $this->holdTargetOnAThenLetBWait($x, fn () => app(StaffAdministration::class)->updateStaff((string) $y->id, isActive: false));
        $this->assertTrue($this->isActive($y));

        // A: C deactivates X and commits
        app(StaffAdministration::class)->updateStaff((string) $x->id, isActive: false);
        DB::commit();

        // B again: Y is the last active administrator now
        $this->actAsPerson($c);

        try {
            $this->committedOnB(fn () => app(StaffAdministration::class)->updateStaff((string) $y->id, isActive: false));
            $this->fail('the last active administrator was deactivated.');
        } catch (StaffAdministrationRefused $refusal) {
            $this->assertSame(StaffAdministrationRefused::LAST_ADMINISTRATOR, $refusal->reason);
        }

        $this->assertFalse($this->isActive($x));
        $this->assertTrue($this->isActive($y));
    }
}
