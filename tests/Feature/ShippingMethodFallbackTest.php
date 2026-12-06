<?php

namespace Tests\Feature;

use App\Filament\Resources\ShippingMethodResource;
use App\Filament\Resources\ShippingMethodResource\Pages\EditShippingMethod;
use App\Services\Exceptions\ShippingMethodInvalidException;
use App\Services\ShippingMethodCopier;
use App\Services\ShippingMethodInput;
use App\Services\ShippingMethodWriter;
use EasyCo\Extensibility\Hook;
use EasyCo\Extensibility\HookRegistry;
use EasyCo\Pricing\Money;
use EasyCo\Shipping\Carrier\CarrierCapability;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\CarrierRegistry;
use EasyCo\Shipping\Contracts\ShippingMethodRepository;
use EasyCo\Shipping\Enums\ShippingMethodKind;
use EasyCo\Shipping\Exceptions\InvalidShippingMethodException;
use EasyCo\Shipping\Persistence\Eloquent\ShippingMethodModel;
use EasyCo\Shipping\ShippingMethod;
use Filament\Forms\Components\TextInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\BuildsShippingZones;
use Tests\Support\Shipping\FakeRateProvider;
use Tests\TestCase;

require_once __DIR__.'/../Support/Shipping/FakeCarrier.php';

/**
 * MOD-4 / X5: the fallback price of a CARRIER method (`shipping_methods.fallback_minor`) through the entity, the writer, the copier and the admin form, and the
 * form's slot for module fields. The use of the fallback by the quote pipeline is in ShippingQuoteServiceTest.
 */
class ShippingMethodFallbackTest extends TestCase
{
    use BuildsShippingZones;
    use RefreshDatabase;

    private string $zoneId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->zoneId = (string) $this->zone('Bulgaria', 0)->id();
    }

    private function writer(): ShippingMethodWriter
    {
        return app(ShippingMethodWriter::class);
    }

    private function stored(string $id): ShippingMethod
    {
        return app(ShippingMethodRepository::class)->findById($id);
    }

    private function carrierInput(?int $fallback, bool $sets = true, string $name = 'Live'): ShippingMethodInput
    {
        return new ShippingMethodInput(name: $name, kind: 'carrier', carrierCode: 'acme', fallback: $fallback === null ? null : Money::fromMinorUnits($fallback, 'EUR'), setsFallback: $sets);
    }

    /** What a package with a live-rate carrier does. */
    private function rateCarrier(): void
    {
        $this->app->instance(CarrierCapability::RATE->containerKey('acme'), new FakeRateProvider(fn () => []));
        $this->app->make(CarrierRegistry::class)->register(new CarrierRegistration('acme', 'Acme', [CarrierCapability::RATE]));
    }

    public function test_the_column_is_nullable_and_a_method_without_one_reads_null(): void
    {
        $column = collect(DB::select('SHOW COLUMNS FROM shipping_methods'))->firstWhere('Field', 'fallback_minor');

        if ($column === null) {
            $this->markTestSkipped('the column check is MySQL-only (SHOW COLUMNS); the round trip below covers it on every driver');
        }

        $this->assertSame('YES', $column->Null);
        $flat = $this->writer()->create($this->zoneId, new ShippingMethodInput(name: 'Flat', kind: 'flat', price: Money::fromMinorUnits(500, 'EUR')));
        $this->assertNull($this->stored((string) $flat->id())->fallbackMinor());
        $this->assertNull(DB::table('shipping_methods')->where('id', $flat->id())->value('fallback_minor'));
    }

    public function test_a_carrier_method_stores_its_fallback_and_it_survives_a_reload(): void
    {
        $method = $this->writer()->create($this->zoneId, $this->carrierInput(790));

        $this->assertSame(790, $this->stored((string) $method->id())->fallbackMinor());
        $this->assertSame(790, (int) DB::table('shipping_methods')->where('id', $method->id())->value('fallback_minor'));
    }

    public function test_an_update_changes_it_clears_it_and_a_caller_that_does_not_speak_of_it_keeps_it(): void
    {
        $id = (string) $this->writer()->create($this->zoneId, $this->carrierInput(790))->id();

        $this->writer()->update($id, $this->carrierInput(900));
        $this->assertSame(900, $this->stored($id)->fallbackMinor());

        $this->writer()->update($id, $this->carrierInput(null, sets: false, name: 'Renamed'));
        $this->assertSame(900, $this->stored($id)->fallbackMinor(), 'an input that does not state the fallback keeps the stored one');

        $this->writer()->update($id, $this->carrierInput(null));
        $this->assertNull($this->stored($id)->fallbackMinor(), 'stated and empty = cleared');
    }

    public function test_a_change_of_only_the_fallback_is_written_and_audited(): void
    {
        app(\App\Settings\Contracts\SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');
        $id = (string) $this->writer()->create($this->zoneId, $this->carrierInput(790))->id();
        $before = DB::table('activity_log')->count();

        $this->writer()->update($id, $this->carrierInput(800));

        $this->assertGreaterThan($before, DB::table('activity_log')->count(), 'the audit entry of a fallback-only change');
    }

    public function test_switching_a_method_on_or_off_and_copying_it_keep_the_fallback(): void
    {
        $id = (string) $this->writer()->create($this->zoneId, $this->carrierInput(790))->id();

        $this->writer()->setActive($id, false);
        $this->assertSame(790, $this->stored($id)->fallbackMinor());

        $other = (string) $this->zone('Other', 1)->id();
        $result = app(ShippingMethodCopier::class)->copyToZones($id, [$other]);
        $this->assertSame(790, $this->stored((string) $result->created[0]->id())->fallbackMinor());
    }

    public function test_only_a_carrier_method_may_have_one_and_leaving_the_kind_clears_it(): void
    {
        $flat = $this->writer()->create($this->zoneId, new ShippingMethodInput(name: 'Flat', kind: 'flat', price: Money::fromMinorUnits(500, 'EUR'), fallback: Money::fromMinorUnits(100, 'EUR'), setsFallback: true));
        $this->assertNull($this->stored((string) $flat->id())->fallbackMinor(), 'a flat method ignores a fallback (the writer clears what does not belong to the kind)');

        $id = (string) $this->writer()->create($this->zoneId, $this->carrierInput(790))->id();
        $this->writer()->update($id, new ShippingMethodInput(name: 'Now flat', kind: 'flat', price: Money::fromMinorUnits(500, 'EUR'), setsFallback: true));
        $this->assertNull($this->stored($id)->fallbackMinor());

        $this->expectException(InvalidShippingMethodException::class);
        $this->stored($id)->setFallbackMinor(100);
    }

    public function test_a_negative_fallback_is_refused(): void
    {
        $this->expectException(InvalidShippingMethodException::class);

        ShippingMethod::create($this->zoneId, 'Live', ShippingMethodKind::CARRIER, carrierCode: 'acme')->setFallbackMinor(-1);
    }

    public function test_a_fallback_that_is_not_an_amount_is_refused_by_the_writer(): void
    {
        try {
            $this->writer()->create($this->zoneId, $this->carrierInput(-5));
            $this->fail('a negative fallback must be refused');
        } catch (ShippingMethodInvalidException $e) {
            $this->assertArrayHasKey('fallback', $e->errors);
        }
    }

    // --- the form ---------------------------------------------------------------------------------------------------------------

    public function test_a_carrier_method_is_not_editable_without_a_live_rate_provider_and_is_with_one(): void
    {
        $this->actingAsStaff('Administrator');
        $id = (string) $this->writer()->create($this->zoneId, $this->carrierInput(790))->id();
        $model = ShippingMethodResource::getEloquentQuery()->where('shipping_methods.id', $id)->firstOrFail();

        $this->assertFalse(ShippingMethodResource::canEdit($model), 'as before: no module, no editing of a carrier method');
        $this->get(ShippingMethodResource::getUrl('edit', ['record' => $id]))->assertForbidden();

        $this->rateCarrier();

        $this->assertTrue(ShippingMethodResource::canEdit($model));
        $this->get(ShippingMethodResource::getUrl('edit', ['record' => $id]))->assertOk();
    }

    public function test_the_edit_form_shows_the_fallback_and_saves_it(): void
    {
        $this->actingAsStaff('Administrator');
        $this->rateCarrier();
        $id = (string) $this->writer()->create($this->zoneId, $this->carrierInput(790))->id();

        Livewire::test(EditShippingMethod::class, ['record' => $id])
            ->assertFormSet(['fallback' => '7.90'])
            ->fillForm(['fallback' => '8.25'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(825, $this->stored($id)->fallbackMinor());

        Livewire::test(EditShippingMethod::class, ['record' => $id])->fillForm(['fallback' => ''])->call('save')->assertHasNoFormErrors();
        $this->assertNull($this->stored($id)->fallbackMinor());
    }

    // --- the slot for module fields -------------------------------------------------------------------------------------------

    public function test_the_form_slot_is_empty_by_default_and_takes_components_from_the_filter(): void
    {
        $this->assertSame([], ShippingMethodResource::moduleFields());

        Hook::filter('shipping.method.form_fields', static fn (array $fields): array => [...$fields, TextInput::make('module_field'), 'not a component']);

        $fields = ShippingMethodResource::moduleFields();
        $this->assertCount(1, $fields, 'anything that is not a component is dropped');
        $this->assertSame('module_field', $fields[0]->getName());
    }

    public function test_a_failing_slot_listener_never_breaks_the_form(): void
    {
        Hook::filter('shipping.method.form_fields', static fn (array $fields): array => throw new \RuntimeException('module broke'));

        $this->assertSame([], ShippingMethodResource::moduleFields());

        $this->actingAsStaff('Administrator');
        $this->get(ShippingMethodResource::getUrl('create'))->assertOk();
    }

    public function test_the_saved_action_gets_the_method_id_and_the_form_state_and_a_failing_listener_does_not_undo_the_save(): void
    {
        $this->actingAsStaff('Administrator');
        $this->rateCarrier();
        $id = (string) $this->writer()->create($this->zoneId, $this->carrierInput(790))->id();
        $seen = [];
        Hook::action('shipping.method.form_saved', function (string $methodId, array $state) use (&$seen): void {
            $seen = [$methodId, $state['fallback'] ?? null];
        });
        Hook::action('shipping.method.form_saved', static fn () => throw new \RuntimeException('module broke'));

        Livewire::test(EditShippingMethod::class, ['record' => $id])->fillForm(['fallback' => '5.00'])->call('save')->assertHasNoFormErrors();

        $this->assertSame([$id, '5.00'], $seen);
        $this->assertSame(500, $this->stored($id)->fallbackMinor());
        app(HookRegistry::class)->clear('shipping.method.form_saved');
        $this->assertNotNull(ShippingMethodModel::find($id));
    }
}
