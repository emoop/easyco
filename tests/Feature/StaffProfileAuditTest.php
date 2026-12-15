<?php

namespace Tests\Feature;

use App\Filament\Pages\ActivityLogJournal;
use App\Filament\Pages\MyProfile;
use App\Filament\StaffPanelUser;
use App\Models\ActivityLogModel;
use App\Security\Lockout\OwnPasswordLockout;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffAdministrationRefused;
use App\Settings\Contracts\SiteSettingsRepository;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Role;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * STAFF-2: «Моят профил» (the own-password change) and the audit of staff and role changes.
 *
 *  - every ACTIVE staff member reaches the page and changes their own password, with no STAFF_MANAGE; the current password is checked and the wrong ones are counted;
 *  - the other sessions of that member end (AuthenticateSession compares the password hash kept in each session), the acting one stays, with a new id;
 *  - a password set on someone's row ends THEIR sessions;
 *  - each successful change is one entry in the activity log (ActivityLogger), none holds a password or a hash, a refusal writes none.
 */
class StaffProfileAuditTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = 'old-password-1234567';

    private const NEW = 'new-password-7654321';

    private function role(string $name, array $permissions): Role
    {
        $role = Role::create($name, $permissions);
        app(RoleRepository::class)->save($role);

        return $role;
    }

    private function systemRole(string $name): Role
    {
        $roles = app(RoleRepository::class);

        if ($roles->findSystemRoleByName($name) === null) {
            app(StaffSystemRolesSeeder::class)->run($roles);
        }

        return $roles->findSystemRoleByName($name);
    }

    private function staff(string $email, Role $role): StaffPanelUser
    {
        $staff = Staff::create($email, app(PasswordHasher::class)->hash(self::OLD), ucfirst(strstr($email, '@', true)), $role);
        app(StaffRepository::class)->save($staff);

        return StaffPanelUser::find($staff->id());
    }

    private function actAs(StaffPanelUser $user): StaffPanelUser
    {
        $this->app->forgetScopedInstances();
        $this->actingAs($user, 'staff');
        session()->forget('password_hash_staff');

        return $user;
    }

    /** A staff member whose role holds nothing at all: the page must not need a permission. */
    private function nobody(string $email = 'nobody@example.com'): StaffPanelUser
    {
        return $this->staff($email, $this->role('Nothing', []));
    }

    private function admin(string $email = 'admin@example.com'): StaffPanelUser
    {
        return $this->staff($email, $this->systemRole('Administrator'));
    }

    private function service(): StaffAdministration
    {
        return app(StaffAdministration::class);
    }

    private function storedHash(StaffPanelUser $user): string
    {
        return (string) StaffPanelUser::query()->whereKey($user->getKey())->value('password');
    }

    private function logOn(): void
    {
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');
    }

    private function assertRefused(string $reason, callable $call): StaffAdministrationRefused
    {
        try {
            $call();
        } catch (StaffAdministrationRefused $refusal) {
            $this->assertSame($reason, $refusal->reason);
            $this->assertStringNotContainsString('staff.refused', $refusal->getMessage(), 'the message is translated');

            return $refusal;
        }

        $this->fail("expected the refusal «{$reason}»");
    }

    /** @return list<array<string, mixed>> */
    private function entries(): array
    {
        return ActivityLogModel::query()->orderBy('id')->get()->map(fn (ActivityLogModel $row): array => [
            'type' => $row->entity_type, 'id' => $row->entity_id, 'action' => $row->action, 'field' => $row->field,
            'old' => $row->old_value, 'new' => $row->new_value, 'actor' => $row->staff_id === null ? null : (string) $row->staff_id,
        ])->all();
    }

    // ---- the page --------------------------------------------------------------------------------------------------------------------

    public function test_a_staff_member_without_any_permission_reaches_the_page_and_sees_their_data(): void
    {
        $user = $this->actAs($this->nobody());

        $this->get('/admin/profile')->assertOk()->assertSee(__('profile.title'))->assertSee($user->email)->assertSee('Nothing');
    }

    public function test_an_inactive_staff_member_does_not_get_in(): void
    {
        $user = $this->nobody();
        $staff = app(StaffRepository::class)->findById((string) $user->id);
        $staff->deactivate();
        app(StaffRepository::class)->save($staff);

        $this->actAs(StaffPanelUser::find($user->id));

        $this->get('/admin/profile')->assertForbidden();
    }

    public function test_the_own_password_is_changed_from_the_page_without_staff_manage(): void
    {
        $user = $this->actAs($this->nobody());

        Livewire::test(MyProfile::class)
            ->fillForm(['current_password' => self::OLD, 'new_password' => self::NEW, 'new_password_confirmation' => self::NEW])
            ->call('save')
            ->assertHasNoFormErrors();

        $hasher = app(PasswordHasher::class);
        $this->assertTrue($hasher->verify(self::NEW, $this->storedHash($user)));
        $this->assertFalse($hasher->verify(self::OLD, $this->storedHash($user)));
    }

    public function test_a_wrong_current_password_is_a_field_error_and_nothing_is_written(): void
    {
        $user = $this->actAs($this->nobody());
        $before = $this->storedHash($user);

        Livewire::test(MyProfile::class)
            ->fillForm(['current_password' => 'not-the-password-1', 'new_password' => self::NEW, 'new_password_confirmation' => self::NEW])
            ->call('save')
            ->assertHasErrors(['data.current_password']);

        $this->assertSame($before, $this->storedHash($user));
    }

    public function test_the_new_password_must_follow_the_staff_policy_and_match_its_repeat(): void
    {
        $user = $this->actAs($this->nobody());
        $before = $this->storedHash($user);

        Livewire::test(MyProfile::class)
            ->fillForm(['current_password' => self::OLD, 'new_password' => 'short', 'new_password_confirmation' => 'short'])
            ->call('save')
            ->assertHasErrors(['data.new_password']);

        Livewire::test(MyProfile::class)
            ->fillForm(['current_password' => self::OLD, 'new_password' => self::NEW, 'new_password_confirmation' => self::NEW.'x'])
            ->call('save')
            ->assertHasErrors(['data.new_password']);

        $this->assertSame($before, $this->storedHash($user));
    }

    public function test_the_service_checks_the_policy_itself(): void
    {
        $this->actAs($this->nobody());

        $refusal = $this->assertRefused('password_policy', fn () => $this->service()->changeOwnPassword(self::OLD, 'short'));
        $this->assertSame('new_password', $refusal->field);
    }

    public function test_the_same_password_as_the_current_one_is_refused(): void
    {
        $user = $this->actAs($this->nobody());
        $before = $this->storedHash($user);

        $refusal = $this->assertRefused('password_unchanged', fn () => $this->service()->changeOwnPassword(self::OLD, self::OLD));

        $this->assertSame('new_password', $refusal->field);
        $this->assertSame($before, $this->storedHash($user));
    }

    public function test_without_an_acting_staff_member_the_change_is_refused(): void
    {
        $this->assertRefused('no_actor', fn () => $this->service()->changeOwnPassword(self::OLD, self::NEW));
    }

    // ---- the limit on wrong current passwords ---------------------------------------------------------------------------------------

    public function test_five_wrong_current_passwords_lock_the_check_even_for_the_right_one(): void
    {
        Cache::flush();
        $user = $this->actAs($this->nobody());
        $before = $this->storedHash($user);

        for ($i = 1; $i <= 5; $i++) {
            $this->assertRefused('wrong_current_password', fn () => $this->service()->changeOwnPassword('wrong-password-'.$i, self::NEW));
        }

        // locked: the right password is not even looked at
        $refusal = $this->assertRefused('too_many_attempts', fn () => $this->service()->changeOwnPassword(self::OLD, self::NEW));
        $this->assertSame('current_password', $refusal->field);
        $this->assertSame($before, $this->storedHash($user));
        $this->assertGreaterThan(0, app(OwnPasswordLockout::class)->lockedFor((string) $user->id, OwnPasswordLockout::ANY_ADDRESS));
    }

    public function test_the_limit_belongs_to_the_staff_member_not_to_the_others(): void
    {
        Cache::flush();
        $first = $this->actAs($this->nobody('first@example.com'));

        for ($i = 1; $i <= 5; $i++) {
            $this->assertRefused('wrong_current_password', fn () => $this->service()->changeOwnPassword('wrong-password-'.$i, self::NEW));
        }

        $second = $this->actAs($this->nobody('second@example.com'));
        $this->service()->changeOwnPassword(self::OLD, self::NEW);

        $this->assertTrue(app(PasswordHasher::class)->verify(self::NEW, $this->storedHash($second)));
        $this->assertNotNull($first);
    }

    public function test_a_right_current_password_resets_the_count(): void
    {
        Cache::flush();
        $user = $this->actAs($this->nobody());

        for ($i = 1; $i <= 4; $i++) {
            $this->assertRefused('wrong_current_password', fn () => $this->service()->changeOwnPassword('wrong-password-'.$i, self::NEW));
        }

        $this->service()->changeOwnPassword(self::OLD, self::NEW);

        for ($i = 1; $i <= 4; $i++) {
            $this->assertRefused('wrong_current_password', fn () => $this->service()->changeOwnPassword('other-wrong-'.$i, 'third-password-99887'));
        }

        $this->assertSame(0, app(OwnPasswordLockout::class)->lockedFor((string) $user->id, OwnPasswordLockout::ANY_ADDRESS));
    }

    // ---- sessions --------------------------------------------------------------------------------------------------------------------

    private function sessionHashOf(string $storedHash): string
    {
        return Filament::auth()->hashPasswordForCookie($storedHash);
    }

    public function test_session_a_changes_the_password_session_b_is_logged_out_and_a_stays(): void
    {
        $user = $this->actAs($this->nobody());
        $oldHash = $this->storedHash($user);

        // session B: signed in with the old password, its session holds the old hash
        $this->flushSession();
        $this->actingAs(StaffPanelUser::find($user->id), 'staff')->withSession(['password_hash_staff' => $this->sessionHashOf($oldHash)])->get('/admin/profile')->assertOk();

        // session A: the member changes the password on the page
        $this->actAs(StaffPanelUser::find($user->id));
        session()->put('password_hash_staff', $this->sessionHashOf($oldHash));
        $idBefore = session()->getId();
        request()->setLaravelSession(app('session.store'));

        Livewire::test(MyProfile::class)
            ->fillForm(['current_password' => self::OLD, 'new_password' => self::NEW, 'new_password_confirmation' => self::NEW])
            ->call('save')
            ->assertHasNoFormErrors();

        $newHash = $this->storedHash($user);
        $this->assertNotSame($oldHash, $newHash);
        $this->assertSame($this->sessionHashOf($newHash), session('password_hash_staff'), 'the acting session holds the new hash');
        $this->assertNotSame($idBefore, session()->getId(), 'the acting session has a new id');

        // session B's next request: its hash is the old one: logged out
        $this->flushSession();
        $this->app->forgetScopedInstances();
        $this->actingAs(StaffPanelUser::find($user->id), 'staff')->withSession(['password_hash_staff' => $this->sessionHashOf($oldHash)])
            ->get('/admin/profile')->assertRedirectContains('/admin/login');

        // session A's next request: still signed in
        $this->flushSession();
        $this->app->forgetScopedInstances();
        $this->actingAs(StaffPanelUser::find($user->id), 'staff')->withSession(['password_hash_staff' => $this->sessionHashOf($newHash)])
            ->get('/admin/profile')->assertOk();
    }

    public function test_a_password_set_by_another_person_ends_the_sessions_of_that_member(): void
    {
        $admin = $this->admin();
        $target = $this->nobody('target@example.com');
        $oldHash = $this->storedHash($target);

        $this->actAs($admin);
        $this->service()->updateStaff((string) $target->id, password: self::NEW);

        $newHash = $this->storedHash($target);
        $this->assertNotSame($oldHash, $newHash);

        // the target's session held the old hash
        $this->flushSession();
        $this->app->forgetScopedInstances();
        $this->actingAs(StaffPanelUser::find($target->id), 'staff')->withSession(['password_hash_staff' => $this->sessionHashOf($oldHash)])
            ->get('/admin/profile')->assertRedirectContains('/admin/login');

        // the one who set it keeps their own session
        $this->flushSession();
        $this->app->forgetScopedInstances();
        $this->actingAs(StaffPanelUser::find($admin->id), 'staff')->withSession(['password_hash_staff' => $this->sessionHashOf($this->storedHash($admin))])
            ->get('/admin/profile')->assertOk();
    }

    public function test_setting_ones_own_password_on_the_staff_form_keeps_the_acting_session(): void
    {
        $admin = $this->actAs($this->admin());
        $oldHash = $this->storedHash($admin);
        session()->put('password_hash_staff', $this->sessionHashOf($oldHash));
        request()->setLaravelSession(app('session.store'));
        $idBefore = session()->getId();

        $this->service()->updateStaff((string) $admin->id, password: self::NEW);

        $newHash = $this->storedHash($admin);
        $this->assertSame($this->sessionHashOf($newHash), session('password_hash_staff'));
        $this->assertNotSame($idBefore, session()->getId());
        $this->assertSame($newHash, $admin->getAuthPassword(), 'the guard user holds the new hash too, so the end of the request does not write the old one back');
    }

    // ---- the audit -------------------------------------------------------------------------------------------------------------------

    public function test_each_staff_change_is_one_entry_with_actor_target_and_what_changed(): void
    {
        $this->logOn();
        $admin = $this->actAs($this->admin());
        $manager = $this->systemRole('Manager');
        $custom = $this->role('Packers', [Permission::ORDER_MANAGE]);

        $created = $this->service()->createStaff('new@example.com', 'New Person', self::OLD, (string) $manager->id());
        $this->service()->updateStaff((string) $created->id(), roleId: (string) $custom->id());
        $this->service()->updateStaff((string) $created->id(), password: self::NEW);
        $this->service()->updateStaff((string) $created->id(), isActive: false);
        $this->service()->updateStaff((string) $created->id(), isActive: true);

        $this->actAs(StaffPanelUser::find($created->id()));
        $this->service()->changeOwnPassword(self::NEW, 'another-password-4455');

        $id = (string) $created->id();
        $actor = (string) $admin->id;
        $this->assertSame([
            ['type' => 'staff', 'id' => $id, 'action' => 'created', 'field' => 'role', 'old' => null, 'new' => 'Manager', 'actor' => $actor],
            ['type' => 'staff', 'id' => $id, 'action' => 'updated', 'field' => 'role', 'old' => 'Manager', 'new' => 'Packers', 'actor' => $actor],
            ['type' => 'staff', 'id' => $id, 'action' => 'updated', 'field' => 'password', 'old' => null, 'new' => 'changed_by_other', 'actor' => $actor],
            ['type' => 'staff', 'id' => $id, 'action' => 'updated', 'field' => 'state', 'old' => 'active', 'new' => 'inactive', 'actor' => $actor],
            ['type' => 'staff', 'id' => $id, 'action' => 'updated', 'field' => 'state', 'old' => 'inactive', 'new' => 'active', 'actor' => $actor],
            ['type' => 'staff', 'id' => $id, 'action' => 'updated', 'field' => 'password', 'old' => null, 'new' => 'changed_by_self', 'actor' => $id],
        ], $this->entries());
        $this->assertNotNull(ActivityLogModel::query()->first()->occurred_at, 'the time is recorded');
    }

    public function test_a_password_set_on_ones_own_row_by_the_staff_form_is_logged_as_by_self(): void
    {
        $this->logOn();
        $admin = $this->actAs($this->admin());

        $this->service()->updateStaff((string) $admin->id, password: self::NEW);

        $this->assertSame([['type' => 'staff', 'id' => (string) $admin->id, 'action' => 'updated', 'field' => 'password', 'old' => null, 'new' => 'changed_by_self', 'actor' => (string) $admin->id]], $this->entries());
    }

    public function test_each_role_change_is_an_entry_with_the_permissions(): void
    {
        $this->logOn();
        $admin = $this->actAs($this->admin());
        $actor = (string) $admin->id;

        $role = $this->service()->createRole('Packers', [Permission::ORDER_MANAGE->value, Permission::ORDER_VIEW->value]);
        $id = (string) $role->id();
        $this->service()->updateRole($id, 'Packers and labels', [Permission::ORDER_VIEW->value, Permission::SHIPPING_MANAGE->value]);

        $this->assertSame([
            ['type' => 'role', 'id' => $id, 'action' => 'created', 'field' => 'permissions', 'old' => null, 'new' => 'order_manage, order_view', 'actor' => $actor],
            ['type' => 'role', 'id' => $id, 'action' => 'updated', 'field' => 'name', 'old' => 'Packers', 'new' => 'Packers and labels', 'actor' => $actor],
            ['type' => 'role', 'id' => $id, 'action' => 'updated', 'field' => 'permissions_added', 'old' => null, 'new' => 'shipping_manage', 'actor' => $actor],
            ['type' => 'role', 'id' => $id, 'action' => 'updated', 'field' => 'permissions_removed', 'old' => 'order_manage', 'new' => null, 'actor' => $actor],
        ], $this->entries());
    }

    public function test_a_change_that_touches_nothing_is_not_logged(): void
    {
        $this->logOn();
        $admin = $this->actAs($this->admin());
        $role = $this->service()->createRole('Packers', [Permission::ORDER_VIEW->value]);
        ActivityLogModel::query()->delete();

        $this->service()->updateRole((string) $role->id(), 'Packers', [Permission::ORDER_VIEW->value]);
        $this->service()->updateStaff((string) $admin->id);

        $this->assertSame([], $this->entries());
    }

    public function test_a_refused_change_writes_no_entry(): void
    {
        $this->logOn();
        $manager = $this->actAs($this->staff('m@example.com', $this->role('Staff only', [Permission::STAFF_MANAGE])));
        $administrator = $this->systemRole('Administrator');

        $this->assertRefused('own_role', fn () => $this->service()->updateStaff((string) $manager->id, roleId: $administrator->id()));
        $this->assertRefused('permission_too_strong', fn () => $this->service()->createRole('Sneaky', [Permission::SETTINGS_MANAGE->value]));
        $this->assertRefused('wrong_current_password', fn () => $this->service()->changeOwnPassword('wrong-password-1', self::NEW));

        $this->assertSame([], $this->entries());
    }

    public function test_nothing_is_written_while_the_activity_log_is_off(): void
    {
        $admin = $this->actAs($this->admin());

        $this->service()->updateStaff((string) $admin->id, password: self::NEW);

        $this->assertSame(0, ActivityLogModel::count(), 'the staff entries follow the log\'s own switch (admin.activity_log_enabled), like every other entity');
    }

    public function test_the_system_actor_creating_the_first_administrator_is_logged_without_a_staff_member(): void
    {
        $this->logOn();
        $this->systemRole('Administrator');

        $created = $this->service()->createAdministratorAsSystem('first@example.com', 'First', self::OLD);

        $this->assertSame([['type' => 'staff', 'id' => (string) $created->id(), 'action' => 'created', 'field' => 'role', 'old' => null, 'new' => 'Administrator', 'actor' => null]], $this->entries());
    }

    public function test_no_entry_holds_a_password_or_a_hash(): void
    {
        $this->logOn();
        $admin = $this->actAs($this->admin());
        $created = $this->service()->createStaff('new@example.com', 'New Person', 'created-with-password-11', (string) $this->systemRole('Manager')->id());
        $this->service()->updateStaff((string) $created->id(), password: self::NEW);
        $this->actAs(StaffPanelUser::find($created->id()));
        $this->service()->changeOwnPassword(self::NEW, 'another-password-4455');

        $everything = json_encode(ActivityLogModel::query()->get()->toArray());
        $hashes = StaffPanelUser::query()->pluck('password')->all();

        $this->assertNotSame('[]', $everything);

        foreach ([self::OLD, self::NEW, 'created-with-password-11', 'another-password-4455', '$2y$', '$argon', ...$hashes] as $secret) {
            $this->assertStringNotContainsString($secret, $everything, 'no entry holds a password or a hash');
        }

        $this->assertNotNull($admin);
    }

    public function test_the_journal_shows_the_entries_with_names_and_labels(): void
    {
        $this->logOn();
        $admin = $this->actAs($this->admin());
        $target = $this->nobody('target@example.com');
        $this->service()->updateStaff((string) $target->id, password: self::NEW);

        $this->actAs(StaffPanelUser::find($admin->id));
        $this->get(ActivityLogJournal::getUrl())->assertOk();

        Livewire::test(ActivityLogJournal::class)
            ->assertSee(__('journal.entities.staff'))
            ->assertSee('target@example.com')
            ->assertSee(__('journal.fields.staff.password'))
            ->assertSee(__('journal.values.changed_by_other'))
            ->assertDontSee(self::NEW);
    }
}
