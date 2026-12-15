<?php

namespace Tests\Feature;

use App\Filament\Resources\RoleResource\Pages\CreateRole;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\StaffResource\Pages\CreateStaff;
use App\Filament\Resources\StaffResource\Pages\EditStaff;
use App\Filament\StaffPanelUser;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffAdministrationRefused;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Persistence\Eloquent\RoleModel;
use EasyCo\Staff\Persistence\Eloquent\StaffModel;
use EasyCo\Staff\Role;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * SEC-5c: StaffAdministration, the one door for writing a staff member or a role. Each rule is tested on the service (the rights are checked
 * there, whatever a form offers) and, where the form has a say, on the pages.
 *
 *  1. never a stronger role than one's own;  2. not one's own role, not deactivating oneself;  3. never zero ACTIVE administrators.
 * The lock of rule 3 is in StaffAdministrationLockTwoConnectionTest (MySQL).
 */
class StaffAdministrationTest extends TestCase
{
    use RefreshDatabase;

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

    private function staff(string $email, Role $role, bool $active = true): StaffPanelUser
    {
        $staff = Staff::create($email, app(PasswordHasher::class)->hash('original-password'), ucfirst(strstr($email, '@', true)), $role);

        if (! $active) {
            $staff->deactivate();
        }

        app(StaffRepository::class)->save($staff);

        return StaffPanelUser::find($staff->id());
    }

    private function actAs(StaffPanelUser $user): StaffPanelUser
    {
        // the per-request memo of the permissions is for one request; a test acts as several people in turn
        $this->app->forgetScopedInstances();
        $this->actingAs($user, 'staff');

        return $user;
    }

    private function admin(string $email = 'admin@example.com'): StaffPanelUser
    {
        return $this->staff($email, $this->systemRole('Administrator'));
    }

    /** A custom role holding EVERY permission: it may change an administrator, which no other role short of Administrator may. */
    private function everythingRole(): Role
    {
        return $this->role('Everything', Permission::cases());
    }

    private function service(): StaffAdministration
    {
        return app(StaffAdministration::class);
    }

    private function assertRefused(string $reason, callable $call): void
    {
        try {
            $call();
        } catch (StaffAdministrationRefused $refusal) {
            $this->assertSame($reason, $refusal->reason);
            $this->assertNotSame('', $refusal->getMessage());
            $this->assertStringNotContainsString('staff.refused', $refusal->getMessage(), 'the message is translated');

            return;
        }

        $this->fail("expected the refusal «{$reason}», nothing was refused");
    }

    private function stored(StaffPanelUser $user): Staff
    {
        return app(StaffRepository::class)->findById((string) $user->id);
    }

    // ---- rule 1 and 2: a staff member with a custom role [STAFF_MANAGE] -----------------------------------------------------------------

    public function test_a_staff_manager_cannot_give_themself_the_administrator_role(): void
    {
        $manager = $this->staff('s@example.com', $this->role('Staff only', [Permission::STAFF_MANAGE]));
        $administrator = $this->systemRole('Administrator');
        $this->actAs($manager);

        $this->assertRefused('own_role', fn () => $this->service()->updateStaff((string) $manager->id, roleId: $administrator->id()));

        $this->assertSame((string) $manager->role_id, $this->stored($manager)->role()->id(), 'nothing was written');
    }

    public function test_a_staff_manager_cannot_create_a_role_with_a_permission_they_lack(): void
    {
        $manager = $this->actAs($this->staff('s@example.com', $this->role('Staff only', [Permission::STAFF_MANAGE])));
        $before = RoleModel::count();

        $this->assertRefused('permission_too_strong', fn () => $this->service()->createRole('Sneaky', [Permission::STAFF_MANAGE->value, Permission::SETTINGS_MANAGE->value]));
        $this->assertSame($before, RoleModel::count());

        $role = $this->service()->createRole('Same rights', [Permission::STAFF_MANAGE->value]);
        $this->assertSame([Permission::STAFF_MANAGE], app(RoleRepository::class)->findById((string) $role->id())->permissions());
        $this->assertNotNull($manager);
    }

    public function test_a_staff_manager_cannot_edit_a_role_they_do_not_fully_hold_or_widen_one_they_do(): void
    {
        $manager = $this->staff('s@example.com', $this->role('Staff only', [Permission::STAFF_MANAGE]));
        $wider = $this->role('Wider', [Permission::STAFF_MANAGE, Permission::PRODUCT_VIEW]);
        $narrow = $this->role('Narrow', [Permission::STAFF_MANAGE]);
        $this->actAs($manager);

        // the role holds more than the actor does: not theirs to edit, not even to cut down
        $this->assertRefused('permission_too_strong', fn () => $this->service()->updateRole((string) $wider->id(), 'Wider', [Permission::STAFF_MANAGE->value]));
        // a role within their rights may not be widened beyond them
        $this->assertRefused('permission_too_strong', fn () => $this->service()->updateRole((string) $narrow->id(), 'Narrow', [Permission::STAFF_MANAGE->value, Permission::PRODUCT_VIEW->value]));
        $this->assertCount(2, app(RoleRepository::class)->findById((string) $wider->id())->permissions());
        $this->assertSame([Permission::STAFF_MANAGE], app(RoleRepository::class)->findById((string) $narrow->id())->permissions());

        $this->service()->updateRole((string) $narrow->id(), 'Narrow renamed', []);
        $this->assertSame('Narrow renamed', app(RoleRepository::class)->findById((string) $narrow->id())->name());
    }

    public function test_a_system_role_is_refused_by_the_writer_too(): void
    {
        $this->actAs($this->admin());

        $this->assertRefused('system_role', fn () => $this->service()->updateRole((string) $this->systemRole('Manager')->id(), 'Renamed', []));
        $this->assertSame('Manager', $this->systemRole('Manager')->name());
    }

    public function test_a_staff_manager_cannot_change_the_password_of_an_administrator(): void
    {
        $administrator = $this->admin();
        $manager = $this->staff('s@example.com', $this->role('Staff only', [Permission::STAFF_MANAGE]));
        $this->actAs($manager);
        $hash = $this->stored($administrator)->passwordHash();

        $this->assertRefused('target_too_strong', fn () => $this->service()->updateStaff((string) $administrator->id, password: 'another-long-password'));
        $this->assertRefused('target_too_strong', fn () => $this->service()->updateStaff((string) $administrator->id, isActive: false));

        $this->assertSame($hash, $this->stored($administrator)->passwordHash());
        $this->assertTrue($this->stored($administrator)->isActive());
    }

    public function test_a_staff_manager_can_give_a_role_within_their_rights_to_someone_else(): void
    {
        $role = $this->role('Staff only', [Permission::STAFF_MANAGE]);
        $manager = $this->staff('s@example.com', $role);
        $other = $this->staff('o@example.com', $this->role('Nothing', []));
        $this->actAs($manager);

        $this->service()->updateStaff((string) $other->id, roleId: $role->id());

        $this->assertSame($role->id(), $this->stored($other)->role()->id());
    }

    public function test_a_staff_manager_cannot_deactivate_themself_but_can_change_their_own_password(): void
    {
        $manager = $this->actAs($this->staff('s@example.com', $this->role('Staff only', [Permission::STAFF_MANAGE])));

        $this->assertRefused('own_deactivate', fn () => $this->service()->updateStaff((string) $manager->id, isActive: false));
        $this->assertTrue($this->stored($manager)->isActive());

        $this->service()->updateStaff((string) $manager->id, password: 'a-new-long-password');
        $this->assertTrue(app(PasswordHasher::class)->verify('a-new-long-password', $this->stored($manager)->passwordHash()));
    }

    public function test_creating_a_staff_member_with_a_stronger_role_is_refused(): void
    {
        $this->actAs($this->staff('s@example.com', $this->role('Staff only', [Permission::STAFF_MANAGE])));
        $before = StaffModel::count();

        $this->assertRefused('role_too_strong', fn () => $this->service()->createStaff('new@example.com', 'New', 'a-strong-password', (string) $this->systemRole('Administrator')->id()));
        $this->assertSame($before, StaffModel::count());

        $this->service()->createStaff('new@example.com', 'New', 'a-strong-password', (string) $this->role('Same', [Permission::STAFF_MANAGE])->id());
        $this->assertSame($before + 1, StaffModel::count());
    }

    public function test_an_administrator_passes_every_check_of_rule_1(): void
    {
        $this->actAs($this->admin());
        $other = $this->staff('o@example.com', $this->role('Viewer', [Permission::PRODUCT_VIEW]));

        $this->service()->updateStaff((string) $other->id, roleId: (string) $this->systemRole('Manager')->id());
        $this->assertSame('Manager', $this->stored($other)->role()->name());

        $role = $this->service()->createRole('Everything but one', array_map(static fn (Permission $p): string => $p->value, array_slice(Permission::cases(), 1)));
        $this->assertNotNull($role->id());
    }

    // ---- who may act at all ---------------------------------------------------------------------------------------------------------------

    public function test_without_an_acting_staff_member_nothing_is_allowed(): void
    {
        $other = $this->staff('o@example.com', $this->role('Viewer', [Permission::PRODUCT_VIEW]));

        $this->assertRefused('no_permission', fn () => $this->service()->updateStaff((string) $other->id, password: 'another-long-password'));
        $this->assertRefused('no_permission', fn () => $this->service()->createRole('Nobody', []));
        $this->assertRefused('no_permission', fn () => $this->service()->createStaff('x@example.com', 'X', 'a-strong-password', (string) $other->role_id));
    }

    public function test_a_staff_member_without_staff_manage_or_an_inactive_one_is_refused(): void
    {
        $other = $this->staff('o@example.com', $this->role('Viewer', [Permission::PRODUCT_VIEW]));

        $this->actAs($this->staff('m@example.com', $this->systemRole('Manager')));
        $this->assertRefused('no_permission', fn () => $this->service()->updateStaff((string) $other->id, password: 'another-long-password'));

        $this->actAs($this->staff('i@example.com', $this->systemRole('Administrator'), active: false));
        $this->assertRefused('no_permission', fn () => $this->service()->updateStaff((string) $other->id, password: 'another-long-password'));
    }

    // ---- rule 3: never zero active administrators ---------------------------------------------------------------------------------------

    public function test_the_last_active_administrator_cannot_be_demoted_or_deactivated(): void
    {
        $administrator = $this->admin('a@example.com');
        $manager = $this->systemRole('Manager');
        $this->actAs($this->staff('c@example.com', $this->everythingRole()));

        $this->assertRefused('last_administrator', fn () => $this->service()->updateStaff((string) $administrator->id, roleId: (string) $manager->id()));
        $this->assertRefused('last_administrator', fn () => $this->service()->updateStaff((string) $administrator->id, isActive: false));

        $stored = $this->stored($administrator);
        $this->assertSame('Administrator', $stored->role()->name());
        $this->assertTrue($stored->isActive());
    }

    public function test_with_other_active_administrators_both_changes_are_allowed_up_to_the_last_one(): void
    {
        $a = $this->admin('a@example.com');
        $b = $this->admin('b@example.com');
        $d = $this->admin('d@example.com');
        $manager = $this->systemRole('Manager');
        $this->actAs($this->staff('c@example.com', $this->everythingRole()));

        $this->service()->updateStaff((string) $a->id, roleId: (string) $manager->id());
        $this->service()->updateStaff((string) $b->id, isActive: false);

        $this->assertSame('Manager', $this->stored($a)->role()->name());
        $this->assertFalse($this->stored($b)->isActive());

        // d is the last one now
        $this->assertRefused('last_administrator', fn () => $this->service()->updateStaff((string) $d->id, roleId: (string) $manager->id()));
        $this->assertRefused('last_administrator', fn () => $this->service()->updateStaff((string) $d->id, isActive: false));
    }

    public function test_only_active_administrators_count(): void
    {
        $a = $this->admin('a@example.com');
        $this->staff('gone@example.com', $this->systemRole('Administrator'), active: false);   // an inactive administrator is no spare
        $this->actAs($this->staff('c@example.com', $this->everythingRole()));

        $this->assertRefused('last_administrator', fn () => $this->service()->updateStaff((string) $a->id, isActive: false));
    }

    public function test_an_administrator_cannot_demote_or_deactivate_themself_even_with_a_second_administrator(): void
    {
        $a = $this->admin('a@example.com');
        $this->admin('b@example.com');
        $this->actAs($a);

        $this->assertRefused('own_role', fn () => $this->service()->updateStaff((string) $a->id, roleId: (string) $this->systemRole('Manager')->id()));
        $this->assertRefused('own_deactivate', fn () => $this->service()->updateStaff((string) $a->id, isActive: false));

        $this->assertSame('Administrator', $this->stored($a)->role()->name());
        $this->assertTrue($this->stored($a)->isActive());
    }

    public function test_an_administrator_can_deactivate_another_and_reactivate_them(): void
    {
        $a = $this->admin('a@example.com');
        $b = $this->admin('b@example.com');
        $this->actAs($a);

        $this->service()->updateStaff((string) $b->id, isActive: false);
        $this->assertFalse($this->stored($b)->isActive());

        $this->service()->updateStaff((string) $b->id, isActive: true);
        $this->assertTrue($this->stored($b)->isActive());
    }

    // ---- the email rules ---------------------------------------------------------------------------------------------------------------

    public function test_a_duplicate_email_is_refused_whatever_its_case(): void
    {
        $this->actAs($this->admin('a@example.com'));
        $role = $this->role('Viewer', [Permission::PRODUCT_VIEW]);
        $count = StaffModel::count();

        $this->assertRefused('email_taken', fn () => $this->service()->createStaff('A@Example.COM', 'Twin', 'a-strong-password', (string) $role->id()));
        $this->assertSame($count, StaffModel::count());
    }

    // ---- the pages -----------------------------------------------------------------------------------------------------------------------

    public function test_the_create_page_shows_a_duplicate_email_as_a_field_error(): void
    {
        $this->actAs($this->admin('a@example.com'));
        $role = $this->role('Viewer', [Permission::PRODUCT_VIEW]);
        $count = StaffModel::count();

        Livewire::test(CreateStaff::class)
            ->fillForm(['name' => 'Twin', 'email' => 'A@example.com', 'password' => 'a-strong-password', 'role_id' => $role->id()])
            ->call('create')
            ->assertHasFormErrors(['email']);

        $this->assertSame($count, StaffModel::count());
    }

    public function test_the_role_select_offers_only_roles_within_the_actors_rights(): void
    {
        $viewer = $this->role('Viewer', [Permission::PRODUCT_VIEW]);
        $manager = $this->staff('s@example.com', $this->role('Staff and viewer', [Permission::STAFF_MANAGE, Permission::PRODUCT_VIEW]));
        $this->systemRole('Administrator');
        $this->actAs($manager);

        Livewire::test(CreateStaff::class)
            ->assertFormFieldExists('role_id', checkFieldUsing: fn ($field): bool => array_key_exists((string) $viewer->id(), $field->getOptions())
                && ! array_key_exists((string) $this->systemRole('Administrator')->id(), $field->getOptions()));
    }

    public function test_the_edit_page_does_not_offer_a_role_or_the_active_flag_for_oneself_or_a_password_for_someone_stronger(): void
    {
        $administrator = $this->admin('a@example.com');
        $manager = $this->staff('s@example.com', $this->role('Staff only', [Permission::STAFF_MANAGE]));
        $this->actAs($manager);

        Livewire::test(EditStaff::class, ['record' => $manager->id])
            ->assertFormFieldDisabled('role_id')
            ->assertFormFieldDisabled('is_active')
            ->assertFormFieldEnabled('password');

        Livewire::test(EditStaff::class, ['record' => $administrator->id])
            ->assertFormFieldDisabled('role_id')
            ->assertFormFieldDisabled('is_active')
            ->assertFormFieldDisabled('password');
    }

    public function test_the_role_pages_offer_only_the_actors_permissions_and_keep_the_writers_result(): void
    {
        $manager = $this->staff('s@example.com', $this->role('Staff only', [Permission::STAFF_MANAGE, Permission::PRODUCT_VIEW]));
        $this->actAs($manager);

        Livewire::test(CreateRole::class)
            ->assertFormFieldExists('permissions', checkFieldUsing: fn ($field): bool => array_keys($field->getOptions()) === [Permission::PRODUCT_VIEW->value, Permission::STAFF_MANAGE->value]
                || (count($field->getOptions()) === 2 && array_key_exists(Permission::STAFF_MANAGE->value, $field->getOptions())))
            ->fillForm(['name' => 'Within rights', 'permissions' => [Permission::PRODUCT_VIEW->value]])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNotNull(RoleModel::where('name', 'Within rights')->first());

        Livewire::test(CreateRole::class)
            ->fillForm(['name' => 'Too much', 'permissions' => [Permission::SETTINGS_MANAGE->value]])
            ->call('create')
            ->assertHasErrors();

        $this->assertNull(RoleModel::where('name', 'Too much')->first());
    }

    public function test_the_edit_role_page_goes_through_the_writer(): void
    {
        $manager = $this->staff('s@example.com', $this->role('Staff only', [Permission::STAFF_MANAGE, Permission::PRODUCT_VIEW]));
        $custom = $this->role('Viewer', [Permission::PRODUCT_VIEW]);
        $this->actAs($manager);

        Livewire::test(EditRole::class, ['record' => $custom->id()])
            ->fillForm(['name' => 'Viewer renamed', 'permissions' => [Permission::PRODUCT_VIEW->value, Permission::STAFF_MANAGE->value]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Viewer renamed', app(RoleRepository::class)->findById((string) $custom->id())->name());
    }

    public function test_the_edit_page_for_a_role_that_grants_more_than_the_actor_holds_is_not_reachable(): void
    {
        $manager = $this->staff('s@example.com', $this->role('Staff only', [Permission::STAFF_MANAGE]));
        $stronger = $this->role('Stronger', [Permission::STAFF_MANAGE, Permission::SETTINGS_MANAGE]);
        $this->actAs($manager);

        $this->assertFalse(\App\Filament\Resources\RoleResource::canEdit(RoleModel::find($stronger->id())));
        $this->assertTrue(\App\Filament\Resources\RoleResource::canEdit(RoleModel::find($manager->role_id)));
    }

    public function test_the_refusal_is_translated(): void
    {
        $a = $this->admin('a@example.com');
        $this->actAs($a);
        app()->setLocale('bg');

        try {
            $this->service()->updateStaff((string) $a->id, isActive: false);
            $this->fail('expected a refusal');
        } catch (StaffAdministrationRefused $refusal) {
            $this->assertSame(__('staff.refused.own_deactivate', [], 'bg'), $refusal->getMessage());
            $this->assertStringContainsString('Не можеш', $refusal->getMessage());
        }
    }
}
