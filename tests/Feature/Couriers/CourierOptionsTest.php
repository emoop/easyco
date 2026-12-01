<?php

namespace Tests\Feature\Couriers;

use App\Couriers\CourierDirectory;
use App\Couriers\CourierSettings;
use App\Filament\Pages\Settings\CouriersSettings;
use App\Models\ActivityLogModel;
use App\Settings\Contracts\SiteSettingsRepository;
use EasyCo\Shipping\Carrier\CarrierCapability;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\CarrierRegistry;
use EasyCo\Shipping\Carrier\CourierOption;
use EasyCo\Shipping\Exceptions\InvalidCarrierDataException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\EnablesBoxNow;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\TestCase;

/**
 * COUR-3a.1 (courier-integration-design.md §15.6): the per-courier choices «Товарителници» (`waybills`) and the cash-on-delivery receipt
 * (`cod_accounting`). Declared by each courier's own package, stored as the plain setting `couriers.<code>.<key>`, absent or not in the list = the
 * default; one click is offered only where a shipment gateway exists (none does yet).
 */
class CourierOptionsTest extends TestCase
{
    use ActsAsMailStaff;
    use EnablesBoxNow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        // the activity journal is a setting (off by default): the tests that read it need it on
        $this->storeSetting('admin.activity_log_enabled', '1');
    }

    private function directory(): CourierDirectory
    {
        return app(CourierDirectory::class);
    }

    /** Installs a (fake) shipment gateway for BOX NOW: the registry says it provides `label` and the container binds it. */
    private function withBoxNowGateway(): void
    {
        $registry = new CarrierRegistry();
        $registry->register(new CarrierRegistration('boxnow', 'BOX NOW', [CarrierCapability::PICKUP, CarrierCapability::LABEL]));
        $registry->register(new CarrierRegistration('econt', 'Econt', [CarrierCapability::PICKUP]));
        $registry->register(new CarrierRegistration('speedy', 'Speedy', [CarrierCapability::PICKUP]));

        $this->app->instance(CarrierRegistry::class, $registry);
        $this->app->bind(CarrierCapability::LABEL->containerKey('boxnow'), static fn (): object => new \stdClass);
        $this->app->forgetInstance(CourierDirectory::class);
    }

    // ---- the value object ----------------------------------------------------------------------------------------------------------------

    public function test_an_option_resolves_to_the_stored_value_when_allowed_and_to_the_default_otherwise(): void
    {
        $option = CourierOption::waybills();

        $this->assertSame('manual', $option->resolve(null));
        $this->assertSame('manual', $option->resolve(''));
        $this->assertSame('manual', $option->resolve('teleport'));
        $this->assertSame('one_click', $option->resolve('one_click'));
        $this->assertSame('one_click', $option->resolve('  one_click '));
        $this->assertSame('merchant_receipt', CourierOption::codAccounting('merchant_receipt')->resolve('anything else'));
    }

    /** @return array<string, array{string, list<string>, string}> */
    public static function badOptions(): array
    {
        return [
            'a bad key' => ['Bad Key', ['a'], 'a'],
            'no values' => ['fine_key', [], 'a'],
            'a duplicate value' => ['fine_key', ['a', 'a'], 'a'],
            'a bad value' => ['fine_key', ['A b'], 'A b'],
            'a default outside the list' => ['fine_key', ['a', 'b'], 'c'],
        ];
    }

    /** @param list<string> $values */
    #[DataProvider('badOptions')]
    public function test_a_malformed_option_is_refused_when_it_is_declared(string $key, array $values, string $default): void
    {
        $this->expectException(InvalidCarrierDataException::class);

        new CourierOption($key, $values, $default);
    }

    // ---- declared by the packages, stored by the app --------------------------------------------------------------------------------------------

    /** @return array<string, array{string, string}> */
    public static function codValues(): array
    {
        return ['BOX NOW' => ['boxnow', 'merchant_receipt'], 'Speedy' => ['speedy', 'courier_receipt'], 'Econt' => ['econt', 'cod_agreement']];
    }

    #[DataProvider('codValues')]
    public function test_each_courier_declares_waybills_and_its_one_cod_receipt_value_with_the_defaults_when_nothing_is_stored(string $code, string $cod): void
    {
        $keys = array_map(static fn (CourierOption $option): string => $option->key, $this->directory()->optionsOf($code));

        $this->assertSame($code === 'boxnow' ? ['waybills', 'cod_accounting', 'order_number_prefix'] : ['waybills', 'cod_accounting'], $keys);
        $this->assertSame('manual', $this->directory()->option($code, 'waybills'));
        $this->assertSame($cod, $this->directory()->option($code, 'cod_accounting'));
        $this->assertSame([$cod], $this->directory()->optionOf($code, 'cod_accounting')->values);
        $this->assertNull($this->directory()->option($code, 'no_such_option'));
    }

    public function test_an_unknown_courier_declares_no_options(): void
    {
        $this->assertSame([], $this->directory()->optionsOf('not-a-courier'));
        $this->assertNull($this->directory()->option('not-a-courier', 'waybills'));
    }

    public function test_an_unknown_stored_value_reads_as_the_default(): void
    {
        $this->storeSetting('couriers.boxnow.waybills', 'teleport');
        $this->storeSetting('couriers.boxnow.cod_accounting', 'courier_receipt');

        $this->assertSame('manual', $this->directory()->option('boxnow', 'waybills'));
        $this->assertSame('merchant_receipt', $this->directory()->option('boxnow', 'cod_accounting'), 'a value of another courier is not in BOX NOW\'s list');
    }

    public function test_a_stored_one_click_without_a_gateway_behaves_as_manual_and_is_never_rewritten_by_reading(): void
    {
        // Econt has no voucher gateway (BOX NOW has had one since COUR-3a.5)
        $this->storeSetting('couriers.econt.waybills', 'one_click');

        $this->assertFalse($this->directory()->hasGateway('econt'));
        $this->assertSame('one_click', $this->directory()->option('econt', 'waybills'), 'the stored choice');
        $this->assertSame('manual', $this->directory()->waybillMode('econt'), 'how it behaves');
        $this->assertSame('one_click', $this->stored('couriers.econt.waybills'));
    }

    public function test_only_box_now_has_the_label_capability_so_only_it_can_be_one_click(): void
    {
        $this->assertTrue($this->directory()->hasGateway('boxnow'));
        $this->assertFalse($this->directory()->hasGateway('econt'));
        $this->assertFalse($this->directory()->hasGateway('speedy'));

        foreach (['boxnow', 'econt', 'speedy'] as $code) {
            $this->storeSetting("couriers.{$code}.waybills", 'one_click');
        }

        $this->assertSame('one_click', $this->directory()->waybillMode('boxnow'));
        $this->assertSame('manual', $this->directory()->waybillMode('econt'));
        $this->assertSame('manual', $this->directory()->waybillMode('speedy'));
    }

    public function test_a_stored_one_click_with_a_gateway_behaves_as_one_click(): void
    {
        $this->withBoxNowGateway();
        $this->storeSetting('couriers.boxnow.waybills', 'one_click');

        $this->assertTrue($this->directory()->hasGateway('boxnow'));
        $this->assertSame('one_click', $this->directory()->waybillMode('boxnow'));
        $this->assertFalse($this->directory()->hasGateway('econt'));
        $this->assertSame('manual', $this->directory()->waybillMode('econt'));
    }

    public function test_the_settings_service_reads_a_choice_with_the_default_when_absent(): void
    {
        $vault = app(CourierSettings::class);

        $this->assertSame('manual', $vault->option('speedy', CourierOption::waybills()));

        app(SiteSettingsRepository::class)->set('couriers.speedy.waybills', 'one_click');
        $this->assertSame('one_click', $vault->option('speedy', CourierOption::waybills()));
    }

    // ---- the «Куриери» page --------------------------------------------------------------------------------------------------------------------

    public function test_the_page_shows_manual_and_the_hint_and_offers_one_click_only_where_there_is_a_gateway(): void
    {
        $this->actAsPanelAdministrator();

        $component = Livewire::test(CouriersSettings::class);

        // COUR-UI-1: ONE courier is shown at a time, so each courier is opened in turn (the checks are the same as before, per courier)
        foreach (['boxnow' => 'merchant_receipt', 'speedy' => 'courier_receipt', 'econt' => 'cod_agreement'] as $code => $value) {
            $component->set('courier', $code);
            $html = $component->html();

            $this->assertSame('manual', $component->get("data.{$code}.options.waybills"), $code);
            $this->assertNull($component->get("data.{$code}.options.cod_accounting"), 'a one-value choice has no form state: nothing is posted');
            $this->assertStringContainsString('data.'.$code.'.options.waybills', $html, 'the two-value choice is still a field');
            $this->assertStringNotContainsString('data.'.$code.'.options.cod_accounting', $html, 'a one-value choice is not a Select');
            $this->assertStringContainsString('data-courier-option="'.$code.'.cod_accounting"', $html, 'it is shown as text');
            $this->assertStringContainsString(e(__('couriers.options.waybills')), $html);
            $this->assertStringContainsString(e(__('couriers.options.values.manual')), $html);

            if ($code === 'boxnow') {
                // COUR-3a.5: BOX NOW has the label capability, so «С един клик» is offered and the «no gateway» hint is gone
                $this->assertStringContainsString(e(__('couriers.options.values.one_click')), $html);
                $this->assertStringNotContainsString(e(__('couriers.options.waybills_no_gateway')), $html);
            } else {
                $this->assertStringContainsString(e(__('couriers.options.waybills_no_gateway')), $html);
                $this->assertStringNotContainsString(e(__('couriers.options.values.one_click')), $html, 'one click is not offered: Econt and Speedy have no gateway');
            }
            // the text: the label, the ONE value's label and the hint (an info icon now), for the shown courier only
            $this->assertSame(1, substr_count($html, e(__('couriers.options.cod_accounting'))), $code);
            $this->assertSame(1, substr_count($html, e(__('couriers.options.cod_accounting_help'))), $code);
            $this->assertSame(1, substr_count($html, e(__('couriers.options.values.'.$value))), 'the shown courier shows its own value once');
        }
    }

    public function test_a_save_writes_nothing_for_a_one_value_choice_even_when_a_value_is_forced_into_the_form(): void
    {
        $this->actAsPanelAdministrator();

        $component = Livewire::test(CouriersSettings::class);
        $component->set('data.boxnow.options.cod_accounting', 'merchant_receipt')->call('save')->assertHasNoErrors();

        $this->assertNull($this->stored('couriers.boxnow.cod_accounting'));
        $this->assertSame(0, ActivityLogModel::query()->where('field', 'like', '%.cod_accounting')->count());

        // a value stored earlier is left exactly as it is, and the choice still reads through CourierDirectory
        $this->storeSetting('couriers.speedy.cod_accounting', 'courier_receipt');
        Livewire::test(CouriersSettings::class)->call('save')->assertHasNoErrors();

        $this->assertSame('courier_receipt', $this->stored('couriers.speedy.cod_accounting'));
        $this->assertSame('courier_receipt', $this->directory()->option('speedy', 'cod_accounting'));
        $this->assertSame(0, ActivityLogModel::query()->where('field', 'like', '%.cod_accounting')->count());
    }

    public function test_a_stored_one_click_shows_as_manual_on_the_page_and_a_save_does_not_rewrite_it(): void
    {
        $this->actAsPanelAdministrator();
        $this->storeSetting('couriers.speedy.waybills', 'one_click');

        $component = Livewire::test(CouriersSettings::class)->set('courier', 'speedy');
        $this->assertSame('manual', $component->get('data.speedy.options.waybills'));

        $component->call('save')->assertHasNoErrors();

        $this->assertSame('one_click', $this->stored('couriers.speedy.waybills'), 'the stored text is kept');
    }

    public function test_saving_without_a_change_writes_no_option_and_no_journal_line_for_one(): void
    {
        $this->actAsPanelAdministrator();

        Livewire::test(CouriersSettings::class)->call('save')->assertHasNoErrors();

        $this->assertNull($this->stored('couriers.boxnow.waybills'));
        $this->assertNull($this->stored('couriers.boxnow.cod_accounting'));
        $this->assertSame(0, ActivityLogModel::query()->where('field', 'like', '%.waybills')->count());
    }

    public function test_with_a_gateway_one_click_is_offered_saved_journalled_and_the_default_is_stored_as_absent(): void
    {
        $this->withBoxNowGateway();
        $this->actAsPanelAdministrator();

        $component = Livewire::test(CouriersSettings::class);
        $this->assertStringContainsString(e(__('couriers.options.values.one_click')), $component->html());
        $this->assertStringNotContainsString(e(__('couriers.options.waybills_no_gateway')), $component->html(), 'BOX NOW has a gateway: no no-gateway hint');
        $component->set('courier', 'econt');
        $this->assertStringContainsString(e(__('couriers.options.waybills_no_gateway')), $component->html(), 'Econt has none');
        $component->set('courier', 'boxnow');

        $component->set('data.boxnow.options.waybills', 'one_click')->call('save')->assertHasNoErrors();

        $this->assertSame('one_click', $this->stored('couriers.boxnow.waybills'));
        $line = ActivityLogModel::query()->where('field', 'couriers.boxnow.waybills')->latest('id')->first();
        $this->assertNotNull($line, 'a changed choice writes a journal line');
        $this->assertSame('one_click', $line->new_value);

        Livewire::test(CouriersSettings::class)->set('data.boxnow.options.waybills', 'manual')->call('save')->assertHasNoErrors();

        $this->assertNull($this->stored('couriers.boxnow.waybills'), 'the default is stored as absent');
    }

    public function test_the_order_number_prefix_is_a_text_option_with_an_empty_default_and_a_pattern(): void
    {
        $option = $this->directory()->optionOf('boxnow', 'order_number_prefix');

        $this->assertNotNull($option);
        $this->assertTrue($option->isText());
        $this->assertSame('', $this->directory()->option('boxnow', 'order_number_prefix'));
        $this->assertNull($this->directory()->optionOf('econt', 'order_number_prefix'));

        foreach (['', 'TEST', 'abc123', 'ABCDEFGH'] as $good) {
            $this->assertTrue($option->accepts($good), $good);
        }

        foreach (['ABCDEFGHI', 'TE-ST', 'TE ST', 'ТЕСТ', "TEST
", '#1'] as $bad) {
            $this->assertFalse($option->accepts($bad), $bad);
        }

        $this->storeSetting('couriers.boxnow.order_number_prefix', 'bad prefix!');
        $this->assertSame('', $this->directory()->option('boxnow', 'order_number_prefix'), 'a stored bad value reads as the default');
        $this->storeSetting('couriers.boxnow.order_number_prefix', 'TEST');
        $this->assertSame('TEST', $this->directory()->option('boxnow', 'order_number_prefix'));
    }

    public function test_a_text_option_must_have_no_values_and_a_default_that_matches_its_pattern(): void
    {
        foreach ([['x_prefix', ['a'], '', '/^[a-z]*$/D'], ['x_prefix', [], 'A1', '/^[a-z]*$/D']] as [$key, $values, $default, $pattern]) {
            try {
                new CourierOption($key, $values, $default, $pattern);
                $this->fail('must be refused');
            } catch (InvalidCarrierDataException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_page_saves_clears_and_journals_the_prefix_and_refuses_a_bad_one(): void
    {
        $this->actAsPanelAdministrator();

        Livewire::test(CouriersSettings::class)->set('data.boxnow.options.order_number_prefix', 'TEST')->call('save')->assertHasNoErrors();
        $this->assertSame('TEST', $this->stored('couriers.boxnow.order_number_prefix'));
        $this->assertSame('TEST', ActivityLogModel::query()->where('field', 'couriers.boxnow.order_number_prefix')->latest('id')->first()?->new_value);

        Livewire::test(CouriersSettings::class)->set('data.boxnow.options.order_number_prefix', 'TE-ST')->call('save')->assertHasErrors();
        $this->assertSame('TEST', $this->stored('couriers.boxnow.order_number_prefix'), 'a bad prefix changes nothing');

        Livewire::test(CouriersSettings::class)->set('data.boxnow.options.order_number_prefix', '')->call('save')->assertHasNoErrors();
        $this->assertNull($this->stored('couriers.boxnow.order_number_prefix'), 'an emptied prefix is stored as absent');
    }

    public function test_a_value_outside_the_list_is_ignored_on_save(): void
    {
        $this->actAsPanelAdministrator();

        Livewire::test(CouriersSettings::class)->set('data.boxnow.options.waybills', 'teleport')->call('save');

        $this->assertNull($this->stored('couriers.boxnow.waybills'));
    }

    public function test_no_secret_is_on_the_form_or_in_the_journal_when_the_options_are_shown_and_saved(): void
    {
        $this->withBoxNowGateway();
        $this->enableBoxNow();
        $this->actAsPanelAdministrator();

        $component = Livewire::test(CouriersSettings::class);
        $component->set('data.boxnow.options.waybills', 'one_click')->call('save')->assertHasNoErrors();

        $this->assertStringNotContainsString(self::FAKE_SECRET, $component->html());
        $this->assertStringNotContainsString(self::FAKE_SECRET, json_encode(\Livewire\invade($component)->lastState->getSnapshot()));
        $this->assertNull($component->get('data.boxnow.test.client_secret'), 'a secret is never filled into the form');

        foreach (ActivityLogModel::query()->get() as $line) {
            $this->assertStringNotContainsString(self::FAKE_SECRET, (string) json_encode($line->getAttributes()));
        }
    }
}
