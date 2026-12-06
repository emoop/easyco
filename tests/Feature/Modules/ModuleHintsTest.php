<?php

namespace Tests\Feature\Modules;

use App\Filament\Pages\Settings\CouriersSettings;
use App\Filament\Pages\Settings\ModulesSettings;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Modules\ModuleHintLines;
use App\Modules\ModuleHints;
use EasyCo\Modules\ComposerModuleSource;
use EasyCo\Modules\LicenceChecker;
use EasyCo\Modules\ModulePoints;
use EasyCo\Modules\ModuleRegistry;
use EasyCo\Modules\ModuleSource;
use EasyCo\Order\Enums\OrderStatus;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\Fixtures\Modules\FakeModule\Manifest;
use Tests\Fixtures\Modules\FakeModule\PointsProvider;
use Tests\Support\FakeModules;
use Tests\Support\MakesLicenceKeys;
use Tests\TestCase;

/** MOD-4 / X6: the two neutral hint lines. Shown only with no provider and the switch off; never on the storefront; and the small MOD-3 fix (key length). */
class ModuleHintsTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use FakeModules;
    use MakesLicenceKeys;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetFakeModule();
        $this->newKeyPair();
        app()->setLocale('bg');
        $this->actAsPanelAdministrator();
    }

    protected function tearDown(): void
    {
        $this->resetFakeModule();
        parent::tearDown();
    }

    private function line(): string
    {
        return (string) __('couriers.module_hint.waybill');
    }

    /** A module that provides one-click for $courier (X2 declared; the gateway itself is not needed for this check). */
    private function installProvider(string $courier): void
    {
        config(['easyco.module_api' => '1.2', 'easyco.licence_public_keys' => ['test-1' => $this->publics['test-1']], 'app.url' => 'https://shop.example.bg']);
        PointsProvider::$courier = $courier;
        Manifest::$override = ['provider' => PointsProvider::class, 'requiresModuleApi' => '^1.2'];
        $path = $this->fixturePath();
        $this->app->singleton(ModuleSource::class, fn () => new ComposerModuleSource(static fn (): array => [['name' => 'fixture/fake-module', 'path' => $path]]));
        $this->app->forgetInstance(ModuleRegistry::class);
        $this->app->forgetInstance(ModulePoints::class);
        $this->app->forgetInstance(ModuleHintLines::class);
        $this->app->forgetScopedInstances();
        app(LicenceChecker::class)->save('fake-module', $this->key());
        $this->app->forgetScopedInstances();
        app(ModuleRegistry::class)->boot($this->app);
    }

    public function test_the_line_is_for_econt_and_speedy_only_when_nothing_provides_it_and_the_switch_is_off(): void
    {
        $lines = app(ModuleHintLines::class);

        $this->assertSame($this->line(), $lines->oneClickWaybill('econt'));
        $this->assertSame($this->line(), $lines->oneClickWaybill('speedy'));
        $this->assertNull($lines->oneClickWaybill('boxnow'), 'BOX NOW has one-click in the core');
        $this->assertNull($lines->oneClickWaybill(null));
        $this->assertNull($lines->oneClickWaybill('someone-else'));

        app(ModuleHints::class)->setHidden(true);
        $this->assertNull($lines->oneClickWaybill('econt'), 'hidden by the switch');
        $this->assertNull($lines->oneClickWaybillWithLink('speedy'));
    }

    public function test_the_line_is_gone_for_a_courier_a_module_provides(): void
    {
        $this->installProvider('econt');

        $lines = app(ModuleHintLines::class);

        $this->assertNull($lines->oneClickWaybill('econt'), 'a module provides it');
        $this->assertSame($this->line(), $lines->oneClickWaybill('speedy'), 'the other courier has no provider');
    }

    public function test_the_courier_page_shows_the_line_under_the_choice_and_not_when_hidden_or_for_box_now(): void
    {
        $component = Livewire::test(CouriersSettings::class);

        foreach (['econt', 'speedy'] as $code) {
            $this->assertStringContainsString(e($this->line()), $component->set('courier', $code)->html(), $code);
        }
        $this->assertStringNotContainsString(e($this->line()), $component->set('courier', 'boxnow')->html());

        app(ModuleHints::class)->setHidden(true);
        $this->assertStringNotContainsString(e($this->line()), Livewire::test(CouriersSettings::class)->set('courier', 'econt')->html());
    }

    private function econtOrder(): string
    {
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: OrderStatus::CONFIRMED)['orderId'];
        DB::table('orders')->where('id', $orderId)->update(['carrier_code' => 'econt']);

        return $orderId;
    }

    /** The helper text of the mounted «Номер на товарителница» field, as the modal draws it. */
    private function trackingHelp(string $orderId): string
    {
        $page = Livewire::test(ViewOrder::class, ['record' => $orderId])
            ->mountAction(TestAction::make('record_tracking')->schemaComponent(true, 'infolist'))
            ->instance();

        $field = collect((fn () => $this->getMountedActionSchema())->call($page)->getFlatComponents())->first(fn ($c): bool => method_exists($c, 'getName') && $c->getName() === 'number');

        return (string) $field->getChildSchema($field::BELOW_CONTENT_SCHEMA_KEY)?->toHtml();
    }

    public function test_the_order_tracking_field_shows_the_line_with_a_link_for_econt_and_not_when_hidden_or_for_box_now(): void
    {
        $html = $this->trackingHelp($this->econtOrder());
        $this->assertStringContainsString('data-module-hint="waybill"', $html);
        $this->assertStringContainsString(e($this->line()), $html);
        $this->assertStringContainsString(e(ModulesSettings::getUrl()), $html, 'the link to the «Модули» page');

        $boxnow = $this->econtOrder();
        DB::table('orders')->where('id', $boxnow)->update(['carrier_code' => 'boxnow']);
        $this->assertStringNotContainsString('data-module-hint', $this->trackingHelp($boxnow));

        app(ModuleHints::class)->setHidden(true);
        $this->assertStringNotContainsString('data-module-hint', $this->trackingHelp($this->econtOrder()));
    }

    public function test_the_order_line_is_gone_when_a_module_provides_the_courier(): void
    {
        $this->installProvider('econt');

        $this->assertStringNotContainsString('data-module-hint', $this->trackingHelp($this->econtOrder()));
    }

    public function test_the_storefront_never_shows_it(): void
    {
        foreach (['/', '/checkout'] as $url) {
            $html = (string) $this->get($url)->getContent();
            $this->assertStringNotContainsString('data-module-hint', $html, $url);
            $this->assertStringNotContainsString(e((string) __('couriers.module_hint.waybill')), $html, $url);
        }
    }

    public function test_the_hint_words_exist_in_both_languages_and_the_lang_files_stay_in_step(): void
    {
        $bg = require base_path('lang/bg/couriers.php');
        $en = require base_path('lang/en/couriers.php');

        $this->assertSame(array_keys($bg['module_hint']), array_keys($en['module_hint']));
        $this->assertStringContainsString('Куриери Про', $bg['module_hint']['waybill']);
    }

    // --- the MOD-3 review fix: a key longer than 4096 characters ----------------------------------------------------------------------

    #[DataProvider('keyLengths')]
    public function test_a_key_over_4096_characters_is_refused_and_nothing_is_stored(int $length, bool $stored): void
    {
        $this->installProvider('econt');
        $text = str_repeat('a', $length);

        Livewire::test(ModulesSettings::class)->call('saveKey', 'fake-module', $text);

        $this->assertSame($stored, app(\EasyCo\Modules\LicenceStore::class)->read('fake-module') === $text);
    }

    /** @return array<string, array{int, bool}> */
    public static function keyLengths(): array
    {
        return ['4096 is the limit and is accepted' => [4096, true], '4097 is refused' => [4097, false], 'a pasted file' => [200000, false]];
    }

    public function test_the_refused_key_leaves_the_stored_one_and_the_journal_alone(): void
    {
        $this->installProvider('econt');
        $before = app(\EasyCo\Modules\LicenceStore::class)->read('fake-module');
        $journal = DB::table('activity_log')->count();

        Livewire::test(ModulesSettings::class)->call('saveKey', 'fake-module', str_repeat('b', 5000));

        $this->assertSame($before, app(\EasyCo\Modules\LicenceStore::class)->read('fake-module'));
        $this->assertSame($journal, DB::table('activity_log')->count());
    }

    // --- module_api 1.2 --------------------------------------------------------------------------------------------------------------

    #[DataProvider('ranges')]
    public function test_module_api_1_2_accepts_modules_that_ask_for_1_0_1_1_or_1_2(string $range, bool $loads): void
    {
        config(['easyco.module_api' => '1.2']);
        Manifest::$override = ['requiresModuleApi' => $range];

        $module = $this->registry(moduleApi: '1.2')->modules()[0];

        $this->assertSame($loads, $module->isCompatible(), $range);
    }

    /** @return array<string, array{string, bool}> */
    public static function ranges(): array
    {
        return ['^1.0' => ['^1.0', true], '^1.1' => ['^1.1', true], '^1.2' => ['^1.2', true], '1.1 exact' => ['1.1', false], '^2.0' => ['^2.0', false], '^1.3' => ['^1.3', false]];
    }
}
