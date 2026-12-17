<?php

namespace Tests\Feature\Shipments;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Shipments\PanelDefaults;
use App\Shipments\RefusedField;
use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use App\Shipments\VoucherMessages;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\InstallsFakeCourierModule;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\Fixtures\Modules\FakeModule\PointsProvider;
use Tests\Support\FakeModules;
use Tests\Support\MakesLicenceKeys;
use Tests\TestCase;

/**
 * VAL-2d (module_api 1.8): a module's refusal may name ONE field of its panel (the core says «Check the field “…”» in its own words), and a module may declare default
 * values for its panel fields (the core seeds the keys that are still unset). Both are checked by the core: a bad key, label or value is ignored and logged by reason only.
 */
class ModulePanelFieldRefusalTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use FakeModules;
    use InstallsFakeCourierModule;
    use MakesLicenceKeys;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareCourierShop();
        $this->actingAsAdministrator();
    }

    protected function tearDown(): void
    {
        $this->resetFakeModule();
        parent::tearDown();
    }

    /** The module with the two-field panel, refusing with a named field; `$defaults` null = it declares none. */
    private function module(string $mode = 'refuse_field', mixed $defaults = null, bool $declare = false): void
    {
        PointsProvider::$panelView = 'fake-module::fields';
        PointsProvider::$assemblerMode = $mode;
        PointsProvider::$declareDefaults = $declare || $defaults !== null;
        PointsProvider::$panelDefaults = $defaults;
        $this->installCourierModule();
    }

    private function page(string $orderId): Testable
    {
        return Livewire::test(ViewOrder::class, ['record' => $orderId])->assertOk();
    }

    /** The core's notice for a label, as the page sends it: the label escaped (a notification's title is printed as sanitised HTML). */
    private function notice(string $label): string
    {
        return (string) __('shipments.notify.field', ['field' => e($label)]);
    }

    private function generic(): string
    {
        return VoucherMessages::reason(ShipmentResult::REFUSAL_BAD_INPUT, 'boxnow');
    }

    // ---- part 1: a refusal names the field ------------------------------------------------------------------------------------------------

    public function test_a_refusal_with_a_valid_field_gives_the_named_notice_and_marks_the_field(): void
    {
        $this->module();
        $orderId = $this->lockerOrderId();
        $page = $this->page($orderId);
        $this->assertStringNotContainsString('aria-invalid', $page->html(), 'nothing is marked before a refusal');

        $page->call('createVoucher')->assertNotified($this->notice('Weight (grams)'));

        $this->assertSame('Check the field “Weight (grams)”.', $this->notice('Weight (grams)'));
        $this->assertSame(1, preg_match('/<input[^>]*aria-invalid="true"[^>]*voucherInput\.weight|<input[^>]*voucherInput\.weight[^>]*aria-invalid="true"/', $page->html()), 'the named input is marked');
        $this->assertSame(0, preg_match('/<select[^>]*aria-invalid/', $page->html()), 'only the named field');
        $this->assertSame(0, DB::table('shipments')->where('order_id', $orderId)->count(), 'a refusal is before any attempt row');
    }

    public function test_the_result_keeps_the_closed_code_and_carries_the_field(): void
    {
        $this->module();
        $result = app(ShipmentService::class)->create($this->lockerOrderId(), 'boxnow', '', '2', self::SENDER);

        $this->assertSame([ShipmentResult::REFUSED, ShipmentResult::REFUSAL_BAD_INPUT, 'weight', 'Weight (grams)'], [$result->kind, $result->code, $result->field?->key, $result->field?->label]);
    }

    public function test_the_notice_is_in_both_registers_with_the_core_wording(): void
    {
        $this->assertSame('Check the field “Тегло (грама)”.', __('shipments.notify.field', ['field' => 'Тегло (грама)'], 'en'));
        $this->assertSame('Проверете полето „Тегло (грама)“.', __('shipments.notify.field', ['field' => 'Тегло (грама)'], 'bg'));
    }

    /** @return array<string, array{string}> */
    public static function badKeys(): array
    {
        return [
            'capital letter' => ['Weight'], 'starts with a digit' => ['1weight'], 'a dash' => ['weight-g'], 'a dot (a nested key)' => ['weight.x'],
            'a space' => ['wei ght'], 'empty' => [''], 'over 32 characters' => [str_repeat('a', 33)], 'markup' => ['"><b>'],
        ];
    }

    #[DataProvider('badKeys')]
    public function test_a_key_that_is_not_a_voucher_input_key_gives_the_generic_notice(string $key): void
    {
        $this->module();
        PointsProvider::$refusalField = $key;
        Log::spy();

        $this->page($this->lockerOrderId())->call('createVoucher')->assertNotified($this->generic());

        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c): bool => $m === 'Shipment refusal field ignored.' && $c === ['reason' => 'key_invalid'])->atLeast()->once();
    }

    public function test_a_key_the_panel_does_not_bind_gives_the_generic_notice_and_marks_nothing(): void
    {
        $this->module();
        PointsProvider::$refusalField = 'colour';
        Log::spy();

        $page = $this->page($this->lockerOrderId())->call('createVoucher')->assertNotified($this->generic());

        $this->assertStringNotContainsString('aria-invalid', $page->html());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c): bool => $m === 'Shipment refusal field ignored.' && $c === ['reason' => 'key_not_bound'])->once();
    }

    /** @return array<string, array{string}> */
    public static function badLabels(): array
    {
        return [
            'over 60 characters' => [str_repeat('x', 61)], 'blank' => ['   '], 'a newline' => ["Weight\n(grams)"], 'a control character' => ["Weight\x07"],
            'a bidirectional override' => ["Weight \u{202E}(grams)"], 'not valid UTF-8' => ["Weight \xC3\x28"],
        ];
    }

    #[DataProvider('badLabels')]
    public function test_a_label_that_is_not_short_plain_text_gives_the_generic_notice(string $label): void
    {
        $this->module();
        PointsProvider::$refusalLabel = $label;
        Log::spy();

        $page = $this->page($this->lockerOrderId())->call('createVoucher')->assertNotified($this->generic());

        $this->assertStringNotContainsString('aria-invalid', $page->html());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c): bool => $m === 'Shipment refusal field ignored.' && $c === ['reason' => 'label_invalid'])->once();
    }

    public function test_a_label_of_exactly_sixty_characters_and_cyrillic_text_are_accepted(): void
    {
        $this->assertNotNull(RefusedField::from('weight', str_repeat('я', 60)));
        $this->assertNull(RefusedField::from('weight', str_repeat('я', 61)));
        $this->assertNotNull(RefusedField::from('w', 'Тегло (грама) — „общо“'));
        $this->assertNotNull(RefusedField::from(str_repeat('a', 32), 'x'));
        $this->assertNull(RefusedField::from(null, null), 'no field named: nothing to check, nothing logged');
    }

    public function test_the_log_line_of_an_ignored_field_carries_the_reason_only_never_the_key_or_the_label(): void
    {
        Log::spy();

        RefusedField::from('Bad Key', 'SECRET-LABEL');
        RefusedField::from('weight', str_repeat('SECRET', 20));

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            return $message === 'Shipment refusal field ignored.' && array_keys($context) === ['reason'] && ! str_contains(json_encode($context), 'SECRET') && ! str_contains(json_encode($context), 'Bad Key');
        })->twice();
    }

    public function test_a_label_with_markup_is_shown_as_text_and_never_as_markup(): void
    {
        $this->module();
        PointsProvider::$refusalLabel = '<b>Weight</b> & "x"';
        $order = $this->lockerOrderId();

        $this->page($order)->call('createVoucher')->assertNotified($this->notice('<b>Weight</b> & "x"'));

        // as Filament draws it: the title goes out as sanitised HTML, so the label has to be text by then
        $html = Notification::make()->title($this->notice('<b>Weight</b> & "x"'))->toEmbeddedHtml();
        $this->assertStringNotContainsString('<b>', $html, 'the module\'s markup is never printed as markup');
        $this->assertStringContainsString('&lt;b&gt;Weight&lt;/b&gt; &amp; ', $html);
    }

    public function test_a_refusal_without_a_field_is_exactly_as_before(): void
    {
        $this->module('refuse');

        $this->page($this->lockerOrderId())->call('createVoucher')->assertNotified(VoucherMessages::reason(ShipmentResult::REFUSAL_PHONE_INVALID, 'boxnow'));
    }

    // ---- part 2: default values for the panel fields --------------------------------------------------------------------------------------

    public function test_a_declared_default_is_seeded_on_the_first_render(): void
    {
        $this->module('delegate', ['pay_after' => 'none', 'copies' => 2, 'insure' => true]);

        $this->page($this->lockerOrderId())->assertSet('voucherInput', ['pay_after' => 'none', 'copies' => 2, 'insure' => true]);
    }

    public function test_a_choice_of_the_staff_member_survives_a_re_render_and_a_refused_create(): void
    {
        $this->module('refuse_field', ['pay_after' => 'none', 'weight' => '1000']);
        $page = $this->page($this->lockerOrderId());

        $page->set('voucherInput.pay_after', 'cod')->set('voucherInput.weight', '')->assertSet('voucherInput.pay_after', 'cod')->assertSet('voucherInput.weight', '', 'an emptied field is a value');
        $page->call('$refresh')->assertSet('voucherInput.pay_after', 'cod')->assertSet('voucherInput.weight', '');
        $page->call('createVoucher')->assertNotified($this->notice('Weight (grams)'));
        $page->assertSet('voucherInput.pay_after', 'cod')->assertSet('voucherInput.weight', '', 'a refused create changes nothing');
        $page->call('$refresh')->assertSet('voucherInput.pay_after', 'cod');
    }

    public function test_defaults_that_do_not_pass_are_ignored_and_the_rest_stands(): void
    {
        $this->module('delegate', [
            'ok' => 'yes', 'n' => 3, 'flag' => false,
            'Bad' => 'x', '1x' => 'x', 'a-b' => 'x', 5 => 'x', str_repeat('k', 33) => 'x',
            'float' => 1.5, 'array' => [1], 'null' => null, 'object' => new \stdClass,
            'long' => str_repeat('x', 101), 'newline' => "a\nb", 'bidi' => "a\u{202E}b", 'bytes' => "a\xC3\x28",
        ]);
        Log::spy();

        $page = $this->page($this->lockerOrderId());

        $page->assertSet('voucherInput', ['ok' => 'yes', 'n' => 3, 'flag' => false]);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c): bool => $m === 'Panel defaults ignored.' && array_keys($c) === ['reason'] && in_array($c['reason'], ['key_invalid', 'value_invalid'], true))->atLeast()->once();
    }

    public function test_a_string_of_exactly_one_hundred_characters_passes_and_at_most_twenty_keys_are_taken(): void
    {
        $this->assertSame(['s' => str_repeat('я', 100)], PanelDefaults::from(['s' => str_repeat('я', 100)]));

        $many = [];
        foreach (range(1, 25) as $i) {
            $many['k'.$i] = $i;
        }
        Log::spy();

        $this->assertSame(array_slice($many, 0, 20, true), PanelDefaults::from($many));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c): bool => $c === ['reason' => 'too_many_keys'])->once();
    }

    public function test_a_declaration_that_is_not_an_array_or_throws_is_no_declaration_and_the_page_still_opens(): void
    {
        foreach (['a string', 5, true] as $declared) {
            $this->assertSame([], PanelDefaults::from($declared));
        }
        $this->assertSame([], PanelDefaults::from(null));

        $this->module('delegate', fn () => throw new \RuntimeException('declaration failed on purpose'));
        Log::spy();

        $this->page($this->lockerOrderId())->assertSet('voucherInput', [])->assertSee('data-voucher-panel', false);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m, array $c): bool => $m === 'Panel defaults ignored.' && $c['reason'] === 'declaration_threw' && $c['exception'] === \RuntimeException::class)->atLeast()->once();
    }

    public function test_no_declaration_is_exactly_as_before(): void
    {
        $this->module('delegate');

        $this->assertFalse(app()->bound(CarrierRegistration::panelDefaultsKey('boxnow')));
        $this->page($this->lockerOrderId())->assertSet('voucherInput', []);
    }

    public function test_the_defaults_reach_the_assembler_only_as_what_the_staff_member_sent_and_the_module_still_validates(): void
    {
        $this->module('delegate', ['pay_after' => 'none']);
        $orderId = $this->lockerOrderId();
        $this->app->make(CarrierRegistration::vouchersKey('boxnow'))->answerCreate(FakeVoucherGateway::created());

        $this->page($orderId)->set('voucherInput.weight', '900')->call('createVoucher');

        $this->assertSame(['pay_after' => 'none', 'weight' => '900'], PointsProvider::$lastInput, 'the seeded default is just another value of the form: the assembler gets it as untrusted input');
    }
}
