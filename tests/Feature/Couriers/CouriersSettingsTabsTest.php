<?php

namespace Tests\Feature\Couriers;

use App\Filament\Pages\Settings\CouriersSettings;
use App\Models\ActivityLogModel;
use App\Settings\Contracts\SiteSettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\EnablesBoxNow;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\TestCase;

/** COUR-UI-1: «Куриери» one courier at a time (tabs), the card, the save scope. Every value is fake. */
class CouriersSettingsTabsTest extends TestCase
{
    use ActsAsMailStaff;
    use EnablesBoxNow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->actAsPanelAdministrator();
    }

    private function stored(string $key): ?string
    {
        return app(SiteSettingsRepository::class)->get($key);
    }

    private function shown(Testable $component): ?string
    {
        preg_match('/data-courier-card="([a-z0-9_-]+)"/', $component->html(), $m);

        return $m[1] ?? null;
    }

    public function test_the_first_courier_is_shown_by_default_and_the_url_can_name_another_or_a_nonsense_one(): void
    {
        $this->assertSame('boxnow', $this->shown(Livewire::test(CouriersSettings::class)));
        $this->assertSame('econt', $this->shown(Livewire::withQueryParams(['courier' => 'econt'])->test(CouriersSettings::class)));
        $this->assertSame('speedy', $this->shown(Livewire::withQueryParams(['courier' => 'speedy'])->test(CouriersSettings::class)));
        $this->assertSame('boxnow', $this->shown(Livewire::withQueryParams(['courier' => 'nonsense'])->test(CouriersSettings::class)));
        $this->assertSame('boxnow', $this->shown(Livewire::withQueryParams(['courier' => '../../x'])->test(CouriersSettings::class)));
    }

    public function test_the_selected_tab_is_a_url_property_and_a_forged_value_falls_back(): void
    {
        $component = Livewire::test(CouriersSettings::class)->set('courier', 'econt');

        $this->assertSame('econt', $component->get('courier'));
        $this->assertSame('econt', $this->shown($component));

        $component->set('courier', 'forged');

        $this->assertSame('boxnow', $component->get('courier'));
    }

    public function test_every_installed_courier_has_a_tab_with_its_state(): void
    {
        $html = Livewire::test(CouriersSettings::class)->html();

        foreach (['boxnow', 'econt', 'speedy'] as $code) {
            $this->assertStringContainsString('data-courier-tab="'.$code.'"', $html);
        }

        $this->assertSame(3, substr_count($html, 'data-state="off"'), 'all three are off by default');
    }

    public function test_the_state_of_a_courier_is_off_missing_or_on(): void
    {
        $component = Livewire::test(CouriersSettings::class);
        $this->assertStringContainsString('data-courier-state="off"', $component->html());

        // switched on, nothing filled in for the active environment
        $this->enableBoxNow(withCredentials: false);
        app(SiteSettingsRepository::class)->forget('couriers.boxnow.test.api_host');
        $component = Livewire::test(CouriersSettings::class);
        $this->assertStringContainsString('data-courier-state="missing"', $component->html());
        $this->assertStringContainsString('data-state="missing"', $component->html());

        // filled in (the partner id is optional and does not count)
        $this->enableBoxNow();
        $component = Livewire::test(CouriersSettings::class);
        $this->assertStringContainsString('data-courier-state="ready"', $component->html());
        $this->assertStringContainsString('data-state="ready"', $component->html());
    }

    public function test_saving_one_courier_changes_only_that_courier_and_its_journal_lines(): void
    {
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');
        $this->enableCourier('econt', 'econt-user-stored');
        $snapshot = fn (): array => [
            'enabled' => $this->stored('couriers.econt.enabled'),
            'user' => $this->stored('couriers.econt.test.username'),
            'password' => $this->stored('couriers.econt.test.password'),
        ];
        $before = $snapshot();

        Livewire::test(CouriersSettings::class)->update(
            calls: [['method' => 'save', 'params' => [], 'path' => '']],
            updates: [
                'data.boxnow.enabled' => true,
                'data.boxnow.test.client_id' => 'cid-a',
                'data.boxnow.test.client_secret' => 'secret-a',
            ],
        )->assertHasNoFormErrors();

        $this->assertSame('1', $this->stored('couriers.boxnow.enabled'));
        $this->assertSame('cid-a', $this->stored('couriers.boxnow.test.client_id'));
        $this->assertSame($before, $snapshot(), 'Econt is untouched although it has stored values');
        $this->assertTrue(ActivityLogModel::query()->where('field', 'like', 'couriers.boxnow.%')->exists());
        $this->assertFalse(ActivityLogModel::query()->where('field', 'like', 'couriers.econt.%')->exists(), 'no journal line for the other courier');
        $this->assertFalse(ActivityLogModel::query()->where('field', 'like', 'couriers.speedy.%')->exists());
    }

    public function test_a_value_posted_for_another_courier_is_ignored(): void
    {
        Livewire::test(CouriersSettings::class)->update(
            calls: [['method' => 'save', 'params' => [], 'path' => '']],
            updates: ['data.econt.enabled' => true, 'data.econt.test.username' => 'sneaky'],
        );

        $this->assertNull($this->stored('couriers.econt.enabled'));
        $this->assertNull($this->stored('couriers.econt.test.username'));
    }

    public function test_switching_loads_the_other_couriers_stored_values_and_drops_what_was_typed(): void
    {
        $this->enableCourier('econt', 'econt-user-stored');
        $component = Livewire::test(CouriersSettings::class);
        $component->set('data.boxnow.test.client_id', 'typed-not-saved');

        $component->set('courier', 'econt');

        $this->assertSame('econt-user-stored', $component->get('data.econt.test.username'));
        $this->assertTrue($component->get('data.econt.enabled'));
        $this->assertNull($component->get('data.boxnow'), 'the first courier is no longer in the form');

        $component->set('courier', 'boxnow');

        $this->assertNull($component->get('data.boxnow.test.client_id'), 'what was typed was discarded: the stored value (none) is loaded');
        $this->assertNull($this->stored('couriers.boxnow.test.client_id'));
    }

    public function test_the_active_environment_has_the_badge_and_both_environments_start_closed(): void
    {
        $html = Livewire::test(CouriersSettings::class)->html();

        $this->assertSame(1, substr_count($html, 'data-courier-env-active='), 'one environment is active');
        $this->assertStringContainsString('data-courier-env-active="test"', $html);
        $this->assertStringNotContainsString('data-courier-env-active="production"', $html);
        $this->assertStringContainsString(e(__('couriers.env.active')), $html);

        foreach (['production', 'test'] as $env) {
            $at = strpos($html, 'data-courier-env="'.$env.'"');
            $this->assertNotFalse($at);
            // the nearest Alpine collapse state before the heading is that environment's own section: it starts collapsed
            $state = strrpos(substr($html, 0, $at), 'isCollapsed:');
            $this->assertNotFalse($state, $env.' is collapsible');
            $this->assertMatchesRegularExpression('/^isCollapsed:\s*true/', substr($html, $state, 24), $env.' is collapsed in the markup');
        }

        app(SiteSettingsRepository::class)->set('couriers.boxnow.environment', 'production');
        $html = Livewire::test(CouriersSettings::class)->html();
        $this->assertStringContainsString('data-courier-env-active="production"', $html);
        $this->assertStringNotContainsString('data-courier-env-active="test"', $html);
    }

    public function test_an_environment_header_says_filled_or_missing_and_never_a_value(): void
    {
        $this->enableBoxNow();
        $html = Livewire::test(CouriersSettings::class)->html();

        $this->assertStringContainsString('data-courier-env-filled="1"', $html, 'the test environment is filled');
        $this->assertStringContainsString('data-courier-env-filled="0"', $html, 'production is not');
        $this->assertStringNotContainsString(self::FAKE_SECRET, $html);
        $this->assertStringNotContainsString(Crypt::encryptString(self::FAKE_SECRET), $html);
    }

    public function test_a_validation_error_is_announced_so_the_collapsed_section_opens_and_nothing_is_saved(): void
    {
        $component = Livewire::test(CouriersSettings::class)->update(
            calls: [['method' => 'save', 'params' => [], 'path' => '']],
            updates: ['data.boxnow.enabled' => true, 'data.boxnow.production.api_host' => 'evil.example.com'],
        );

        $component->assertHasFormErrors(['boxnow.production.api_host']);
        $component->assertDispatched('form-validation-error');
        $this->assertStringContainsString('form-validation-error', $component->html(), 'the sections listen for it and open');
        $this->assertNull($this->stored('couriers.boxnow.enabled'));
    }

    public function test_the_card_has_the_one_save_button_and_it_submits_the_form(): void
    {
        $html = Livewire::test(CouriersSettings::class)->html();

        $this->assertSame(1, substr_count($html, 'type="submit"'), 'one save button on the page');
        $this->assertSame(1, substr_count($html, 'data-courier-card='), 'one card');
        $this->assertStringContainsString('novalidate', $html, 'the server validates (UX-0)');
    }
}
