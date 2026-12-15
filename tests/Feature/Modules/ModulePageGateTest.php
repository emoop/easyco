<?php

namespace Tests\Feature\Modules;

use App\Filament\StaffPanelUser;
use EasyCo\Modules\ModuleReason;
use EasyCo\Modules\ModuleRegistry;
use EasyCo\Modules\ModuleSource;
use EasyCo\Modules\ComposerModuleSource;
use EasyCo\Modules\ModuleState;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Role;
use EasyCo\Staff\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\InstallsFakeCourierModule;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\Fixtures\Modules\FakeModule\GatedPage;
use Tests\Fixtures\Modules\FakeModule\Manifest;
use Tests\Fixtures\Modules\FakeModule\NarrowPage;
use Tests\Fixtures\Modules\FakeModule\PermissionedManifest;
use Tests\Fixtures\Modules\FakeModule\WidePage;
use Tests\Support\FakeModules;
use Tests\Support\MakesLicenceKeys;
use Tests\TestCase;

/**
 * SEC-5d (F6): the core wraps every page a module registers. Access = MODULES_MANAGE, or the one permission the module's manifest names for its pages; the page's own
 * canAccess() can only narrow. The module is the test fixture; its pages say nothing (GatedPage), say yes to everyone (WidePage) or no to everyone (NarrowPage).
 */
class ModulePageGateTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use FakeModules;
    use InstallsFakeCourierModule;
    use MakesLicenceKeys;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    private ?string $tempDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareCourierShop();
        app()->setLocale('en');
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== null) {
            @unlink($this->tempDir.'/composer.json');
            @rmdir($this->tempDir);
        }
        $this->resetFakeModule();
        parent::tearDown();
    }

    /** @param list<Permission> $permissions */
    private function actAs(array $permissions): StaffPanelUser
    {
        $role = Role::create('Custom '.Str::uuid(), $permissions);
        app(RoleRepository::class)->save($role);
        $staff = Staff::create('custom-'.Str::uuid().'@example.com', app(PasswordHasher::class)->hash('password123'), 'Custom Tester', $role);
        app(StaffRepository::class)->save($staff);
        $user = StaffPanelUser::find($staff->id());
        $this->actingAs($user, 'staff');
        session()->forget('password_hash_staff');

        return $user;
    }

    /** @param list<class-string> $pages */
    private function installPages(array $pages, ?string $pagePermission = null): void
    {
        $this->installCourierModule();
        Manifest::$override['filamentPages'] = $pages;

        if ($pagePermission !== null) {
            // a package whose manifest also names the permission its pages need: a throw-away composer.json, read by the real ComposerModuleSource
            $this->tempDir = sys_get_temp_dir().'/easyco-gate-'.Str::uuid();
            mkdir($this->tempDir);
            file_put_contents($this->tempDir.'/composer.json', json_encode([
                'name' => 'fixture/fake-module', 'type' => 'easyco-module',
                'extra' => ['easyco-module' => ['code' => 'fake-module', 'manifest' => PermissionedManifest::class]],
            ]));
            Manifest::$override['pagePermission'] = $pagePermission;
            $dir = $this->tempDir;
            $this->app->singleton(ModuleSource::class, fn () => new ComposerModuleSource(static fn (): array => [['name' => 'fixture/fake-module', 'path' => $dir]]));
            $this->app->forgetInstance(ModuleRegistry::class);
            $this->app->forgetScopedInstances();
        }
    }

    // ---- the default: MODULES_MANAGE ----------------------------------------------------------------------------------------------------

    public function test_a_page_that_says_nothing_about_access_is_closed_to_staff_with_an_empty_role(): void
    {
        $this->installPages([GatedPage::class]);
        $this->actAs([]);

        Livewire::test(GatedPage::class)->assertForbidden();
    }

    public function test_it_is_closed_to_a_staff_member_with_other_permissions_only(): void
    {
        $this->installPages([GatedPage::class]);
        $this->actAs([Permission::ORDER_MANAGE, Permission::ORDER_VIEW]);

        Livewire::test(GatedPage::class)->assertForbidden();
    }

    public function test_it_is_open_to_a_staff_member_who_may_manage_modules(): void
    {
        $this->installPages([GatedPage::class]);
        $this->actAs([Permission::MODULES_MANAGE]);

        Livewire::test(GatedPage::class)->assertOk()->assertSee('gated page');
    }

    public function test_it_is_open_to_the_administrator(): void
    {
        $this->installPages([GatedPage::class]);
        $this->actingAsAdministrator();

        Livewire::test(GatedPage::class)->assertOk();
    }

    public function test_a_later_request_of_the_page_is_checked_again_not_only_the_first(): void
    {
        $this->installPages([GatedPage::class]);
        $this->actAs([Permission::MODULES_MANAGE]);
        $page = Livewire::test(GatedPage::class)->assertOk();

        $this->actAs([]);

        $page->call('noop')->assertForbidden();
    }

    // ---- the manifest may name another permission --------------------------------------------------------------------------------------

    public function test_a_permission_named_in_the_manifest_decides_instead_of_modules_manage(): void
    {
        $this->installPages([GatedPage::class], 'order_manage');

        $this->actAs([Permission::MODULES_MANAGE]);
        Livewire::test(GatedPage::class)->assertForbidden();

        $this->actAs([Permission::ORDER_MANAGE]);
        Livewire::test(GatedPage::class)->assertOk();
    }

    public function test_a_manifest_naming_an_unknown_permission_is_refused_at_load_with_a_clear_reason(): void
    {
        $this->installPages([GatedPage::class], 'not_a_permission');

        $module = app(ModuleRegistry::class)->find('fake-module');

        $this->assertNotNull($module);
        $this->assertSame(ModuleState::INVALID, $module->state);
        $this->assertSame(ModuleReason::MANIFEST_BROKEN, $module->reasons[0]->code);
        $this->assertStringContainsString('not_a_permission', $module->reasons[0]->detail);
        $this->assertSame([], app(ModuleRegistry::class)->filamentPages(), 'its pages are not added to the panel');
    }

    // ---- the page's own canAccess() can only narrow ------------------------------------------------------------------------------------

    public function test_a_page_that_says_yes_to_everyone_does_not_widen_access(): void
    {
        $this->installPages([WidePage::class]);
        $this->actAs([]);

        Livewire::test(WidePage::class)->assertForbidden();
    }

    public function test_a_page_that_says_no_narrows_even_for_a_staff_member_the_gate_lets_in(): void
    {
        $this->installPages([NarrowPage::class]);
        $this->actAs([Permission::MODULES_MANAGE]);

        Livewire::test(NarrowPage::class)->assertForbidden();
    }

    public function test_only_a_page_an_active_module_lists_is_a_module_page(): void
    {
        $this->installPages([GatedPage::class]);

        $this->assertNull(app(ModuleRegistry::class)->pageOwner(\stdClass::class));
        $this->assertNotNull(app(ModuleRegistry::class)->pageOwner(GatedPage::class));
    }
}
