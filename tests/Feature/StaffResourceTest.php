<?php

namespace Tests\Feature;

use App\Filament\Resources\StaffResource;
use App\Filament\Resources\StaffResource\Pages\CreateStaff;
use App\Filament\Resources\StaffResource\Pages\EditStaff;
use App\Filament\Resources\StaffResource\Pages\ListStaff;
use App\Filament\StaffPanelUser;
use App\Http\Middleware\ApplyStoreLocale;
use App\Settings\Contracts\SiteSettingsRepository;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Persistence\Eloquent\RoleModel;
use EasyCo\Staff\Persistence\Eloquent\StaffModel;
use EasyCo\Staff\Role;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Exercises the real, production StaffResource — not a test-only
 * fixture. Mirrors the established Livewire-testing convention from
 * Part 1.
 *
 * REAL, DISCOVERED GOTCHA — same one RoleResourceTest documents: tests
 * hitting a real panel route via $this->get(...) must actingAs() a
 * StaffPanelUser, not a plain StaffModel, or Filament\Http\Middleware\
 * Authenticate's canAccessPanel() check 403s regardless of the real
 * permission outcome. This project's own base TestCase::
 * actingAsAdministrator() returns a plain StaffModel (correct for its
 * ~19 JSON-API-route consumers) — deliberately NOT reused here.
 */
class StaffResourceTest extends TestCase
{
    use RefreshDatabase;

    private function persistedRole(string $name = 'Manager', array $permissions = [Permission::PRODUCT_VIEW]): Role
    {
        $role = Role::create($name, $permissions);
        app(RoleRepository::class)->save($role);

        return $role;
    }

    private function staffWithRole(string $roleName): StaffPanelUser
    {
        $roleRepository = app(RoleRepository::class);
        $role = $roleRepository->findSystemRoleByName($roleName);

        if ($role === null) {
            app(StaffSystemRolesSeeder::class)->run($roleRepository);
            $role = $roleRepository->findSystemRoleByName($roleName);
        }

        $email = strtolower(str_replace(' ', '.', $roleName)).'@example.com';
        $staff = Staff::create($email, app(PasswordHasher::class)->hash('password123'), $roleName, $role);
        app(StaffRepository::class)->save($staff);

        return StaffPanelUser::find($staff->id());
    }

    private function actingAsPanelAdministrator(): StaffPanelUser
    {
        $model = $this->staffWithRole('Administrator');
        $this->actingAs($model, 'staff');

        return $model;
    }

    public function test_creating_a_staff_hashes_the_password_through_the_real_hasher(): void
    {
        $this->actingAsPanelAdministrator();
        $role = $this->persistedRole();

        Livewire::test(CreateStaff::class)
            ->fillForm([
                'name' => 'Petar Petrov',
                'email' => 'petar@example.com',
                'password' => 'a-strong-password',
                'role_id' => $role->id(),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $staff = app(StaffRepository::class)->findByEmail('petar@example.com');

        $this->assertNotNull($staff);
        $this->assertTrue(app(PasswordHasher::class)->verify('a-strong-password', $staff->passwordHash()));
    }

    public function test_creating_a_staff_always_starts_active(): void
    {
        $this->actingAsPanelAdministrator();
        $role = $this->persistedRole();

        Livewire::test(CreateStaff::class)
            ->fillForm([
                'name' => 'Petar Petrov',
                'email' => 'petar@example.com',
                'password' => 'a-strong-password',
                'role_id' => $role->id(),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $staff = app(StaffRepository::class)->findByEmail('petar@example.com');

        $this->assertTrue($staff->isActive());
    }

    public function test_editing_a_staff_can_reassign_their_role(): void
    {
        $this->actingAsPanelAdministrator();

        $originalRole = $this->persistedRole('Manager', [Permission::PRODUCT_VIEW]);
        $staff = Staff::create('petar@example.com', app(PasswordHasher::class)->hash('password123'), 'Petar', $originalRole);
        app(StaffRepository::class)->save($staff);

        $newRole = $this->persistedRole('Product Entry', [Permission::PRODUCT_VIEW, Permission::PRODUCT_MANAGE]);

        Livewire::test(EditStaff::class, ['record' => $staff->id()])
            ->fillForm([
                'role_id' => $newRole->id(),
                'is_active' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $reloaded = app(StaffRepository::class)->findById($staff->id());

        $this->assertSame($newRole->id(), $reloaded->role()->id());
    }

    public function test_editing_a_staff_can_deactivate_and_reactivate(): void
    {
        // The acting Administrator is a second, real, active Staff row —
        // deactivating $staff below never risks tripping the
        // last-active-staff guard.
        $this->actingAsPanelAdministrator();

        $role = $this->persistedRole();
        $staff = Staff::create('petar@example.com', app(PasswordHasher::class)->hash('password123'), 'Petar', $role);
        app(StaffRepository::class)->save($staff);

        Livewire::test(EditStaff::class, ['record' => $staff->id()])
            ->fillForm(['is_active' => false, 'role_id' => $role->id()])
            ->call('save')
            ->assertHasNoFormErrors();

        $reloaded = app(StaffRepository::class)->findById($staff->id());
        $this->assertFalse($reloaded->isActive());

        Livewire::test(EditStaff::class, ['record' => $staff->id()])
            ->fillForm(['is_active' => true, 'role_id' => $role->id()])
            ->call('save')
            ->assertHasNoFormErrors();

        $reloaded = app(StaffRepository::class)->findById($staff->id());
        $this->assertTrue($reloaded->isActive());
    }

    /**
     * The most important test in this file — proves
     * EditStaff::handleRecordUpdate()'s last-active-staff guard actually
     * blocks the update, keeps the record active, and surfaces a real
     * danger notification, rather than silently locking every human out
     * of the panel.
     */
    public function test_deactivating_the_last_active_staff_member_is_blocked(): void
    {
        $admin = $this->actingAsPanelAdministrator();
        $adminRoleId = (string) $admin->role_id;

        Livewire::test(EditStaff::class, ['record' => $admin->id])
            ->fillForm(['is_active' => false, 'role_id' => $adminRoleId])
            ->call('save')
            ->assertNotified();

        $reloaded = app(StaffRepository::class)->findById((string) $admin->id);
        $this->assertTrue($reloaded->isActive());
    }

    /**
     * Real, end-to-end proof of the lang-file retrofit on this
     * notification specifically — set via SiteSettingsRepository
     * directly, then apply it exactly the way a real request's
     * ApplyStoreLocale middleware would (Livewire::test(...) never runs
     * that middleware itself, since it never traverses the HTTP kernel —
     * this mirrors the manual dev-DB check already used for
     * ApplyStoreLocale itself: invoking handle() directly to get the
     * real, production behavior without a full HTTP round trip).
     */
    public function test_the_last_active_staff_notification_is_translated(): void
    {
        $admin = $this->actingAsPanelAdministrator();
        $adminRoleId = (string) $admin->role_id;

        app(SiteSettingsRepository::class)->set('site.locale', 'bg');
        app(ApplyStoreLocale::class)->handle(request(), fn ($request) => response(''));

        Livewire::test(EditStaff::class, ['record' => $admin->id])
            ->fillForm(['is_active' => false, 'role_id' => $adminRoleId])
            ->call('save')
            ->assertNotified(__('staff.notifications.cannot_deactivate_last_active', [], 'bg'));

        $reloaded = app(StaffRepository::class)->findById((string) $admin->id);
        $this->assertTrue($reloaded->isActive());
    }

    /** Confirms the guard is specifically about the LAST one, not deactivation in general. */
    public function test_deactivating_one_of_several_active_staff_succeeds(): void
    {
        $this->actingAsPanelAdministrator();

        $role = $this->persistedRole();
        $staff = Staff::create('petar@example.com', app(PasswordHasher::class)->hash('password123'), 'Petar', $role);
        app(StaffRepository::class)->save($staff);

        Livewire::test(EditStaff::class, ['record' => $staff->id()])
            ->fillForm(['is_active' => false, 'role_id' => $role->id()])
            ->call('save')
            ->assertHasNoFormErrors();

        $reloaded = app(StaffRepository::class)->findById($staff->id());
        $this->assertFalse($reloaded->isActive());
    }

    public function test_leaving_the_password_field_blank_on_edit_keeps_the_existing_hash(): void
    {
        $this->actingAsPanelAdministrator();

        $role = $this->persistedRole();
        $originalHash = app(PasswordHasher::class)->hash('original-password');
        $staff = Staff::create('petar@example.com', $originalHash, 'Petar', $role);
        app(StaffRepository::class)->save($staff);

        Livewire::test(EditStaff::class, ['record' => $staff->id()])
            ->fillForm(['password' => '', 'role_id' => $role->id(), 'is_active' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $reloaded = app(StaffRepository::class)->findById($staff->id());
        $this->assertSame($originalHash, $reloaded->passwordHash());
    }

    public function test_name_and_email_fields_are_disabled_on_the_edit_form(): void
    {
        $this->actingAsPanelAdministrator();

        $role = $this->persistedRole();
        $staff = Staff::create('petar@example.com', app(PasswordHasher::class)->hash('password123'), 'Petar', $role);
        app(StaffRepository::class)->save($staff);

        Livewire::test(EditStaff::class, ['record' => $staff->id()])
            ->assertFormFieldDisabled('name')
            ->assertFormFieldDisabled('email');
    }

    public function test_the_real_permission_matrix_across_all_three_shipped_roles(): void
    {
        $this->actingAsPanelAdministrator();
        $this->get(StaffResource::getUrl('index'))->assertOk();
        $this->get(StaffResource::getUrl('create'))->assertOk();

        // See RoleResourceTest's identical comment: the panel's
        // AuthenticateSession middleware stores the acting user's
        // password hash under 'password_hash_staff' and logs out
        // (redirecting instead of reaching this Resource's own 403) on
        // a mismatch — real when switching actingAs() to a different
        // user mid-test, as this test deliberately does.
        $manager = $this->staffWithRole('Manager');
        $this->actingAs($manager, 'staff');
        session()->forget('password_hash_staff');
        $this->get(StaffResource::getUrl('index'))->assertForbidden();
        $this->get(StaffResource::getUrl('create'))->assertForbidden();

        $productEntry = $this->staffWithRole('Product Entry');
        $this->actingAs($productEntry, 'staff');
        session()->forget('password_hash_staff');
        $this->get(StaffResource::getUrl('index'))->assertForbidden();
        $this->get(StaffResource::getUrl('create'))->assertForbidden();
    }

    // ---- STAFF-fix-1 -------------------------------------------------------------------------------------------------------

    /**
     * The «Роля» column was empty for every row: StaffModel had no role() relation, so the column's `role.name` state path
     * resolved to null. STAFF-fix-1.1: a system role shows its Bulgarian label (keyed by its code), a custom one its name as typed,
     * the same text the edit form's role select shows as its option label.
     */
    public function test_the_list_shows_each_staff_members_role(): void
    {
        app()->setLocale('bg');
        $admin = $this->actingAsPanelAdministrator();

        $warehouse = $this->persistedRole('Склад');
        $petar = Staff::create('petar@example.com', app(PasswordHasher::class)->hash('password123'), 'Petar', $warehouse);
        app(StaffRepository::class)->save($petar);

        // a CUSTOM role that happens to be called «Administrator» is not the system role: it shows its name as typed
        $lookalike = $this->persistedRole('Administrator');
        $maria = Staff::create('maria@example.com', app(PasswordHasher::class)->hash('password123'), 'Maria', $lookalike);
        app(StaffRepository::class)->save($maria);

        Livewire::test(ListStaff::class)
            ->assertCanSeeTableRecords(StaffModel::all())
            ->assertTableColumnStateSet('role.name', 'Administrator', $admin->id)   // the stored name is unchanged
            ->assertTableColumnFormattedStateSet('role.name', 'Администратор', $admin->id)
            ->assertTableColumnFormattedStateSet('role.name', 'Склад', $petar->id())
            ->assertTableColumnFormattedStateSet('role.name', 'Administrator', $maria->id())
            ->assertSeeText('Администратор')
            ->assertSeeText('Склад');

        $this->assertSame('Administrator', RoleModel::find($admin->role_id)->name);
    }

    public function test_the_role_select_shows_the_bulgarian_labels_of_the_system_roles_and_custom_names_as_typed(): void
    {
        app()->setLocale('bg');
        $this->actingAsPanelAdministrator();
        app(StaffSystemRolesSeeder::class)->run(app(RoleRepository::class));   // all three system roles
        $warehouse = $this->persistedRole('Склад');

        $repository = app(RoleRepository::class);
        $expected = [
            (int) $repository->findSystemRoleByName('Administrator')->id() => 'Администратор',
            (int) $repository->findSystemRoleByName('Manager')->id() => 'Мениджър',
            (int) $repository->findSystemRoleByName('Product Entry')->id() => 'Въвеждане на продукти',
            (int) $warehouse->id() => 'Склад',
        ];

        Livewire::test(CreateStaff::class)
            ->assertFormFieldExists('role_id', function (Select $field) use ($expected): bool {
                $this->assertSame($expected, $field->getOptions());

                return true;
            });
    }

    public function test_every_list_column_has_a_translated_label(): void
    {
        $this->actingAsPanelAdministrator();
        // bg, the admin's language: in en some translated labels ("Name") are the same text as Filament's default
        app()->setLocale('bg');

        $table = Livewire::test(ListStaff::class)->instance()->getTable();

        $this->assertSame('Създаден', $table->getColumn('created_at')->getLabel());

        foreach ($table->getColumns() as $name => $column) {
            $this->assertNotSame(ucfirst(str_replace('_', ' ', (string) str($name)->afterLast('.'))), $column->getLabel(), "column {$name} shows Filament's default label");
        }
    }

    public function test_creating_a_staff_with_a_weak_password_is_refused(): void
    {
        $this->actingAsPanelAdministrator();
        $role = $this->persistedRole();

        foreach ([
            'a' => 'too_short',
            'abcdefghijk' => 'too_short',      // 11 bytes: a customer could have it, a staff member may not
            'petar@example.com' => 'same_as_email',
            'password1234' => 'common',
        ] as $password => $problem) {
            Livewire::test(CreateStaff::class)
                ->fillForm(['name' => 'Petar', 'email' => 'petar@example.com', 'password' => $password, 'role_id' => $role->id()])
                ->call('create')
                ->assertHasFormErrors(['password'])
                ->assertSeeText(__('staff.password.'.$problem));
        }

        $this->assertNull(app(StaffRepository::class)->findByEmail('petar@example.com'));
    }

    public function test_creating_a_staff_without_a_password_is_refused(): void
    {
        $this->actingAsPanelAdministrator();
        $role = $this->persistedRole();

        Livewire::test(CreateStaff::class)
            ->fillForm(['name' => 'Petar', 'email' => 'petar@example.com', 'password' => '', 'role_id' => $role->id()])
            ->call('create')
            ->assertHasFormErrors(['password' => 'required']);

        $this->assertNull(app(StaffRepository::class)->findByEmail('petar@example.com'));
    }

    public function test_creating_a_staff_with_a_twelve_character_password_is_accepted(): void
    {
        $this->actingAsPanelAdministrator();
        $role = $this->persistedRole();

        Livewire::test(CreateStaff::class)
            ->fillForm(['name' => 'Petar', 'email' => 'petar@example.com', 'password' => 'kx7-Lm2q9-Rt', 'role_id' => $role->id()])
            ->call('create')
            ->assertHasNoFormErrors();

        $staff = app(StaffRepository::class)->findByEmail('petar@example.com');
        $this->assertTrue(app(PasswordHasher::class)->verify('kx7-Lm2q9-Rt', $staff->passwordHash()));
    }

    public function test_editing_a_staff_with_a_weak_password_is_refused_and_keeps_the_hash(): void
    {
        $this->actingAsPanelAdministrator();

        $role = $this->persistedRole();
        $originalHash = app(PasswordHasher::class)->hash('original-password');
        $staff = Staff::create('petar@example.com', $originalHash, 'Petar', $role);
        app(StaffRepository::class)->save($staff);

        Livewire::test(EditStaff::class, ['record' => $staff->id()])
            ->fillForm(['password' => 'a', 'role_id' => $role->id(), 'is_active' => true])
            ->call('save')
            ->assertHasFormErrors(['password'])
            ->assertSeeText(__('staff.password.too_short'));

        $this->assertSame($originalHash, app(StaffRepository::class)->findById($staff->id())->passwordHash());
    }

    public function test_editing_a_staff_with_a_strong_password_changes_it(): void
    {
        $this->actingAsPanelAdministrator();

        $role = $this->persistedRole();
        $staff = Staff::create('petar@example.com', app(PasswordHasher::class)->hash('original-password'), 'Petar', $role);
        app(StaffRepository::class)->save($staff);

        Livewire::test(EditStaff::class, ['record' => $staff->id()])
            ->fillForm(['password' => 'kx7-Lm2q9-Rt-new', 'role_id' => $role->id(), 'is_active' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $reloaded = app(StaffRepository::class)->findById($staff->id());
        $this->assertTrue(app(PasswordHasher::class)->verify('kx7-Lm2q9-Rt-new', $reloaded->passwordHash()));
    }

    /** Existing passwords are never re-checked: a staff member whose old password is below today's rule can still be edited. */
    public function test_an_existing_weak_password_is_not_forced_to_change(): void
    {
        $this->actingAsPanelAdministrator();

        $role = $this->persistedRole();
        $weakHash = app(PasswordHasher::class)->hash('a');
        $staff = Staff::create('petar@example.com', $weakHash, 'Petar', $role);
        app(StaffRepository::class)->save($staff);

        $other = $this->persistedRole('Склад');

        Livewire::test(EditStaff::class, ['record' => $staff->id()])
            ->fillForm(['password' => '', 'role_id' => $other->id(), 'is_active' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $reloaded = app(StaffRepository::class)->findById($staff->id());
        $this->assertSame($weakHash, $reloaded->passwordHash());
        $this->assertSame($other->id(), $reloaded->role()->id());
    }

    // ---- STAFF-fix-1.1: the minimum counts characters (UTF-8), not bytes ---------------------------------------------------

    public function test_a_cyrillic_password_needs_twelve_letters_for_staff(): void
    {
        $this->actingAsPanelAdministrator();
        $role = $this->persistedRole();

        foreach (['абвгде', 'абвгдежзийк'] as $password) {   // 6 letters = 12 bytes; 11 letters = 22 bytes
            Livewire::test(CreateStaff::class)
                ->fillForm(['name' => 'Petar', 'email' => 'petar@example.com', 'password' => $password, 'role_id' => $role->id()])
                ->call('create')
                ->assertHasFormErrors(['password'])
                ->assertSeeText(__('staff.password.too_short'));
        }

        $this->assertNull(app(StaffRepository::class)->findByEmail('petar@example.com'));

        Livewire::test(CreateStaff::class)
            ->fillForm(['name' => 'Petar', 'email' => 'petar@example.com', 'password' => 'абвгдежзийкл', 'role_id' => $role->id()])
            ->call('create')
            ->assertHasNoFormErrors();

        $staff = app(StaffRepository::class)->findByEmail('petar@example.com');
        $this->assertTrue(app(PasswordHasher::class)->verify('абвгдежзийкл', $staff->passwordHash()));
    }
}
