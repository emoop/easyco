<?php

namespace Tests\Feature;

use App\Filament\Pages\ActivityLogJournal;
use App\Filament\StaffPanelUser;
use App\Models\ActivityLogModel;
use App\Settings\Contracts\SiteSettingsRepository;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Exercises the real, production ActivityLogJournal page — the global,
 * non-product-scoped browse view. Fixture helpers mirror
 * ProductActivityLogTest's own established shapes.
 */
class ActivityLogJournalTest extends TestCase
{
    use RefreshDatabase;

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

    private function actingAsStaffRole(string $roleName): StaffPanelUser
    {
        $model = $this->staffWithRole($roleName);
        $this->actingAs($model, 'staff');
        session()->forget('password_hash_staff');

        return $model;
    }

    public function test_the_nav_link_and_direct_access_are_both_hidden_and_forbidden_when_the_setting_is_off_regardless_of_role(): void
    {
        app(SiteSettingsRepository::class)->forget('admin.activity_log_enabled');

        $this->actingAsStaffRole('Administrator');
        $this->assertFalse(ActivityLogJournal::shouldRegisterNavigation());
        $this->get(ActivityLogJournal::getUrl())->assertForbidden();

        $this->actingAsStaffRole('Manager');
        $this->assertFalse(ActivityLogJournal::shouldRegisterNavigation());
        $this->get(ActivityLogJournal::getUrl())->assertForbidden();
    }

    public function test_the_nav_link_is_visible_and_access_is_ok_for_administrator_when_the_setting_is_on(): void
    {
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');

        $this->actingAsStaffRole('Administrator');

        $this->assertTrue(ActivityLogJournal::shouldRegisterNavigation());
        $this->get(ActivityLogJournal::getUrl())->assertOk();
    }

    public function test_manager_and_product_entry_are_forbidden_even_when_the_setting_is_on(): void
    {
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');

        $this->actingAsStaffRole('Manager');
        $this->assertFalse(ActivityLogJournal::shouldRegisterNavigation());
        $this->get(ActivityLogJournal::getUrl())->assertForbidden();

        $this->actingAsStaffRole('Product Entry');
        $this->assertFalse(ActivityLogJournal::shouldRegisterNavigation());
        $this->get(ActivityLogJournal::getUrl())->assertForbidden();
    }

    /** SEC-5e (F13): the journal's setting and permission were checked only when the page was opened; every later request of the open page checks them again */
    public function test_a_later_request_of_the_open_journal_is_refused_once_the_setting_is_off(): void
    {
        $this->actingAsStaffRole('Administrator');
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');

        $component = Livewire::test(ActivityLogJournal::class);
        $component->call('sortTable', 'occurred_at')->assertSuccessful();

        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '0');

        $component->call('sortTable', 'occurred_at')->assertForbidden();
    }

    public function test_a_later_request_of_the_open_journal_is_refused_once_the_permission_is_gone(): void
    {
        $this->actingAsStaffRole('Administrator');
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');

        $component = Livewire::test(ActivityLogJournal::class);

        // the open page now driven by a staff member without SETTINGS_MANAGE
        $this->actingAs($this->staffWithRole('Manager'), 'staff');
        session()->forget('password_hash_staff');
        $this->app->forgetScopedInstances();

        $component->call('sortTable', 'occurred_at')->assertForbidden();
    }

    public function test_the_table_shows_rows_across_every_entity_type(): void
    {
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');
        $this->actingAsStaffRole('Administrator');

        ActivityLogModel::create([
            'entity_type' => 'product',
            'entity_id' => '1',
            'action' => 'created',
            'occurred_at' => now(),
        ]);
        ActivityLogModel::create([
            'entity_type' => 'price_list_item',
            'entity_id' => '42',
            'action' => 'updated',
            'field' => 'amount',
            'old_value' => '10.00',
            'new_value' => '12.00',
            'occurred_at' => now(),
        ]);

        $component = Livewire::test(ActivityLogJournal::class);
        $rows = $component->instance()->getTable()->getRecords();

        $this->assertCount(2, $rows);
        $this->assertSame(
            ['price_list_item', 'product'],
            $rows->pluck('entity_type')->sort()->values()->all(),
        );
    }

    public function test_searching_by_entity_id_returns_only_that_products_rows(): void
    {
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');
        $this->actingAsStaffRole('Administrator');

        ActivityLogModel::create([
            'entity_type' => 'product',
            'entity_id' => 'product-aaa',
            'action' => 'created',
            'occurred_at' => now(),
        ]);
        ActivityLogModel::create([
            'entity_type' => 'product',
            'entity_id' => 'product-bbb',
            'action' => 'created',
            'occurred_at' => now(),
        ]);

        $component = Livewire::test(ActivityLogJournal::class)
            ->searchTable('product-aaa');

        $rows = $component->instance()->getTable()->getRecords();

        $this->assertCount(1, $rows);
        $this->assertSame('product-aaa', $rows->first()->entity_id);
    }

    /** @return list<string> the entity ids the journal lists after the day filter */
    private function idsForDays(?string $from, ?string $until): array
    {
        return Livewire::test(ActivityLogJournal::class)
            ->filterTable('occurred_at', ['from' => $from, 'until' => $until])
            ->instance()->getTable()->getRecords()->pluck('entity_id')->sort()->values()->all();
    }

    /** FIX-1: the day a merchant picks is a STORE day; the log keeps UTC. */
    public function test_the_day_filter_is_a_store_day_in_winter_and_in_summer(): void
    {
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');
        app(SiteSettingsRepository::class)->set('site.timezone', 'Europe/Sofia');
        $this->actingAsStaffRole('Administrator');

        // 01:30 in Sofia on 15.01 is 23:30 UTC on 14.01 (UTC+2); 01:30 on 15.07 is 22:30 UTC on 14.07 (UTC+3); and the minute before the next store midnight.
        foreach (['winter' => '2031-01-14 23:30:00', 'summer' => '2031-07-14 22:30:00', 'winter-late' => '2031-01-15 21:59:00', 'winter-next' => '2031-01-15 22:00:00'] as $id => $utc) {
            ActivityLogModel::create(['entity_type' => 'product', 'entity_id' => $id, 'action' => 'created', 'occurred_at' => $utc]);
        }

        $this->assertSame(['winter', 'winter-late'], $this->idsForDays('2031-01-15', '2031-01-15'), 'from 15.01 until 15.01: 00:00 to 24:00 store time');
        $this->assertSame([], $this->idsForDays('2031-01-14', '2031-01-14'), 'the UTC date of the entry is 14.01, the store day is 15.01');
        $this->assertSame(['winter-next'], $this->idsForDays('2031-01-16', '2031-01-16'), '00:00 on 16.01 store time starts the next day');
        $this->assertSame(['summer'], $this->idsForDays('2031-07-15', '2031-07-15'), 'summer time: UTC+3');
        $this->assertSame([], $this->idsForDays('2031-07-14', '2031-07-14'));
        $this->assertSame(['summer', 'winter', 'winter-late', 'winter-next'], $this->idsForDays(null, null), 'no day, no limit');
        $this->assertSame(['summer', 'winter-next'], $this->idsForDays('2031-01-16', null), 'only «from»: the end stays open');
    }

    public function test_the_store_day_range_follows_the_length_of_the_day_around_a_clock_change(): void
    {
        app(SiteSettingsRepository::class)->set('site.timezone', 'Europe/Sofia');

        // 2031-03-30 is the spring change in Sofia (UTC+2 to UTC+3 at 03:00): a 23-hour day.
        $this->assertSame(['2031-03-29 22:00:00', '2031-03-30 21:00:00'], ActivityLogJournal::utcRange('2031-03-30', '2031-03-30'));
        $this->assertSame([null, null], ActivityLogJournal::utcRange('', 'not a date'));
    }
}
