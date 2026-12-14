<?php

namespace Tests\Feature;

use App\Filament\Pages\ShippingOverview;
use App\Filament\Resources\ShippingMethodResource;
use App\Filament\Resources\ShippingMethodResource\Pages\CreateShippingMethod;
use App\Filament\Resources\ShippingMethodResource\Pages\EditShippingMethod;
use App\Filament\Resources\ShippingMethodResource\Pages\ListShippingMethods;
use App\Services\ShippingMethodSummaryReader;
use EasyCo\Pricing\Money;
use EasyCo\Shipping\Contracts\ShippingMethodRepository;
use EasyCo\Shipping\Enums\ShippingClassMode;
use EasyCo\Shipping\Enums\ShippingDeliveryType;
use EasyCo\Shipping\Enums\ShippingMethodKind;
use EasyCo\Shipping\ShippingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\BuildsShippingZones;
use Tests\TestCase;
use Tests\Support\ReadsSelectOptions;

/**
 * Stage 5f: the courier and delivery type on the methods screens — the two form fields with the list of the
 * couriers already used, the list columns, the pickup-point convenience, the summary text ("Econt · to office") and
 * the "Try it" result grouped by courier. The existing 5d pins are untouched.
 */
class ShippingMethodGroupingResourceTest extends TestCase
{
    use ReadsSelectOptions;
    use BuildsShippingZones;
    use RefreshDatabase;

    private function grouped(string $zoneId, string $name, ?string $courier, ?ShippingDeliveryType $type, int $sort, int $amount = 500, ?int $freeAbove = null, bool $pickup = false): ShippingMethod
    {
        $method = ShippingMethod::create($zoneId, $name, ShippingMethodKind::FLAT, $sort, true, $amount, [], $freeAbove, null, $pickup || in_array($type, [ShippingDeliveryType::OFFICE, ShippingDeliveryType::LOCKER], true), ShippingClassMode::REPLACE, $courier, $type);
        app(ShippingMethodRepository::class)->save($method);

        return $method;
    }

    private function model(string $id): \EasyCo\Shipping\Persistence\Eloquent\ShippingMethodModel
    {
        return ShippingMethodResource::getEloquentQuery()->where('shipping_methods.id', $id)->firstOrFail();
    }

    // ---- the form -------------------------------------------------------------------------------------------

    public function test_the_form_has_the_courier_and_delivers_to_fields_a_fact_line_and_the_help_link_in_both_languages(): void
    {
        $this->zone('Z', 0);
        $this->actingAsStaff('Administrator');

        $page = Livewire::test(CreateShippingMethod::class)
            ->assertFormFieldExists('courier')
            ->assertFormFieldExists('delivers_to');
        $html = html_entity_decode($page->html());

        $this->assertStringContainsString('Courier (optional)', $html);
        $this->assertStringContainsString('Delivers to', $html);
        $this->assertStringContainsString('Customers first choose the courier, then the delivery type. Methods without a courier are listed on their own.', $html);
        $this->assertStringContainsString('/admin/help/shipping#action-method-grouping', $html);
        foreach (['All (address, office, locker)', 'Address only', 'Office or locker only', 'Office only', 'Locker only'] as $option) {
            $this->assertStringContainsString($option, $html);
        }
        $this->assertStringContainsString('target="_blank" rel="noopener noreferrer"', $html);

        App::setLocale('bg');
        $bg = html_entity_decode(Livewire::test(CreateShippingMethod::class)->html());
        $this->assertStringContainsString('Куриер (по избор)', $bg);
        $this->assertStringContainsString('Клиентите първо избират куриер, после вида доставка.', $bg);
        $this->assertStringContainsString('Доставя до', $bg);
        foreach (['Всички (адрес, офис, автомат)', 'Само адрес', 'Само офис или автомат', 'Само офис', 'Само автомат'] as $option) {
            $this->assertStringContainsString($option, $bg);
        }
    }

    public function test_a_method_is_created_with_a_courier_and_a_type_through_the_form_and_kept_by_the_edit_form(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->actingAsStaff('Administrator');

        Livewire::test(CreateShippingMethod::class)
            ->fillForm(['zone_id' => $zone, 'name' => 'To office', 'kind' => 'flat', 'price' => '4,50', 'courier' => '  Econt ', 'delivers_to' => 'office'])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified(__('shipping.methods.notice.created'));

        $row = DB::table('shipping_methods')->first();
        $this->assertSame(['Econt', 'office'], [$row->courier, $row->delivery_type]);

        Livewire::test(EditShippingMethod::class, ['record' => $row->id])
            ->assertFormSet(['courier' => 'Econt', 'delivers_to' => 'office'])
            ->fillForm(['courier' => 'Speedy', 'delivers_to' => 'address'])
            ->call('save')
            ->assertHasNoFormErrors();

        $row = DB::table('shipping_methods')->first();
        $this->assertSame(['Speedy', 'address'], [$row->courier, $row->delivery_type]);
    }

    public function test_the_form_shows_the_service_refusals_on_the_two_fields(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->actingAsStaff('Administrator');

        foreach ([
            ['courier' => str_repeat('x', 1000), 'field' => 'courier'],
            ['courier' => "Eco\x07nt", 'field' => 'courier'],
            ['courier' => "Eco\u{202E}nt", 'field' => 'courier'],
            ['courier' => "Eco\nnt", 'field' => 'courier'],
            ['delivers_to' => 'drone', 'field' => 'delivers_to'],
        ] as $case) {
            $field = $case['field'];
            unset($case['field']);

            Livewire::test(CreateShippingMethod::class)
                ->fillForm(array_merge(['zone_id' => $zone, 'name' => 'X', 'kind' => 'flat', 'price' => '1'], $case))
                ->call('create')
                ->assertHasFormErrors([$field]);
        }

        $this->assertSame(0, DB::table('shipping_methods')->count());
    }

    public function test_the_delivers_to_field_defaults_to_all_destinations_and_its_help_line_follows_the_choice(): void
    {
        $this->zone('Z', 0);
        $this->actingAsStaff('Administrator');

        // Stage 6d2: ONE required field replaces the delivery type and the scope; a new method serves everything.
        $page = Livewire::test(CreateShippingMethod::class)->assertFormSet(['delivers_to' => 'any']);
        $this->assertSame(['any', 'address', 'pickup', 'office', 'locker'], array_keys(ShippingMethodResource::deliversToOptions()));
        $this->assertStringContainsString(
            'The method delivers to an address, an office and a locker.',
            html_entity_decode($page->html()),
        );

        $page->fillForm(['delivers_to' => 'locker'])->assertFormSet(['delivers_to' => 'locker']);
        $this->assertStringContainsString('The method delivers to a locker only.', html_entity_decode($page->html()));
        $this->assertStringNotContainsString('The method delivers to an address, an office and a locker.', html_entity_decode($page->html()));

        // The default line is the one a Bulgarian merchant sees first: a mount renders in the store locale.
        App::setLocale('bg');
        $this->assertStringContainsString('Методът доставя до адрес, офис и автомат.', html_entity_decode(Livewire::test(CreateShippingMethod::class)->html()));
    }

    public function test_the_courier_list_holds_the_installed_and_the_stored_names_once_each(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->grouped($zone, 'A', 'Acme', ShippingDeliveryType::OFFICE, 0);
        $this->grouped($zone, 'B', 'acme', ShippingDeliveryType::ADDRESS, 1);
        $this->grouped($zone, 'C', 'Спиди', null, 2);
        $this->grouped($zone, 'D', null, null, 3);

        $options = array_keys(ShippingMethodResource::courierOptions(null, ShippingMethodResource::storedCouriers()));

        $this->assertEqualsCanonicalizing(['Acme', 'Спиди', 'Econt', 'BOX NOW'], array_map(static fn (string $name): string => $name === 'acme' ? 'Acme' : $name, $options));
        $this->assertNotContains('Speedy', $options, 'an installed courier stored under another spelling is listed once, as stored');

        // the method's own spelling is the one offered while it is the current value, even one nobody else stores
        $current = array_keys(ShippingMethodResource::courierOptions('speedy', ShippingMethodResource::storedCouriers()));
        $this->assertContains('speedy', $current);
        $this->assertNotContains('Спиди', $current);
        $this->assertContains('Gone Courier', array_keys(ShippingMethodResource::courierOptions('Gone Courier', [])));
    }

    public function test_the_courier_list_is_not_capped_and_escapes_a_stored_name(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->grouped($zone, 'A', '"><script>alert(1)</script>', null, 0);

        for ($i = 1; $i <= 60; $i++) {
            $this->grouped($zone, "M{$i}", sprintf('Courier %03d', $i), null, 10 + $i);
        }

        $this->actingAsStaff('Administrator');

        $page = Livewire::test(CreateShippingMethod::class);

        $this->assertStringNotContainsString('<script>alert(1)</script>', $page->html());
        $this->assertCount(61 + 3, ShippingMethodResource::courierOptions(null, ShippingMethodResource::storedCouriers()));
    }

    public function test_a_stored_free_text_courier_survives_opening_and_saving_the_form_unchanged(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $method = $this->grouped($zone, 'A', 'My own van', ShippingDeliveryType::ADDRESS, 0);
        $this->grouped($zone, 'B', 'speedy', ShippingDeliveryType::ADDRESS, 1);
        $this->actingAsStaff('Administrator');

        foreach (DB::table('shipping_methods')->orderBy('id')->pluck('courier', 'id') as $id => $courier) {
            Livewire::test(EditShippingMethod::class, ['record' => $id])
                ->assertFormSet(['courier' => $courier])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($courier, DB::table('shipping_methods')->where('id', $id)->value('courier'));
        }

        $this->assertSame('My own van', DB::table('shipping_methods')->where('id', $method->id())->value('courier'));
    }

    public function test_a_new_courier_is_added_in_the_form_and_saved_and_a_listed_one_keeps_its_spelling(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->actingAsStaff('Administrator');

        Livewire::test(CreateShippingMethod::class)
            ->fillForm(['zone_id' => $zone, 'name' => 'X', 'kind' => 'flat', 'price' => '1'])
            ->callFormComponentAction('courier', 'createOption', data: ['name' => '  My own van '])
            ->assertHasNoFormComponentActionErrors()
            ->assertFormSet(['courier' => 'My own van'])
            ->callFormComponentAction('courier', 'createOption', data: ['name' => 'spEEdy'])
            ->assertFormSet(['courier' => 'Speedy'])
            ->callFormComponentAction('courier', 'createOption', data: ['name' => 'Other van'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('Other van', DB::table('shipping_methods')->value('courier'));
    }

    public function test_an_empty_or_invalid_new_courier_name_is_refused(): void
    {
        $this->zone('Z', 0);
        $this->actingAsStaff('Administrator');

        foreach (['', '   ', str_repeat('x', 101), "Eco\x07nt", "Eco\u{202E}nt"] as $name) {
            Livewire::test(CreateShippingMethod::class)
                ->callFormComponentAction('courier', 'createOption', data: ['name' => $name])
                ->assertHasFormComponentActionErrors(['name'])
                ->assertFormSet(['courier' => null]);
        }

        $this->assertSame('Въведете име на куриера.', __('shipping.methods.courier_new.required', [], 'bg'));
    }

    public function test_the_stored_couriers_are_one_distinct_read_on_the_form_page_only(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->grouped($zone, 'A', 'Econt', ShippingDeliveryType::OFFICE, 0);
        $this->actingAsStaff('Administrator');

        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            if (str_contains($query->sql, 'distinct') && str_contains($query->sql, '`courier`')) {
                $reads++;
            }
        });

        Livewire::test(ListShippingMethods::class);
        $this->assertSame(0, $reads, 'the list page never reads the couriers');

        // Filament 5.12: the options of a searchable select are fetched when its dropdown is opened, no longer while the page is built
        $page = Livewire::test(CreateShippingMethod::class);
        $this->assertSame(0, $reads, 'the form page alone does not read them');

        $this->assertContains('Econt', $this->offeredOptions($page, $this->selectKey($page, 'form', 'courier')));
        $this->assertSame(1, $reads, 'one distinct read when the courier list is opened');
    }

    // ---- the list ---------------------------------------------------------------------------------------------

    public function test_the_list_shows_a_courier_and_a_delivery_type_column_in_the_unchanged_order(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->grouped($zone, 'Econt to office', 'Econt', ShippingDeliveryType::OFFICE, 0);
        $this->grouped($zone, 'Plain', null, null, 1);
        $this->grouped($zone, 'Speedy to address', 'Speedy', ShippingDeliveryType::ADDRESS, 2);
        $this->actingAsStaff('Administrator');

        $page = Livewire::test(ListShippingMethods::class);
        $html = html_entity_decode($page->html());

        $this->assertStringContainsString('Courier (optional)', $html);
        $this->assertStringContainsString('Delivers to', $html);
        $this->assertStringContainsString('Office only', $html);
        $this->assertSame(['Econt to office', 'Plain', 'Speedy to address'], ShippingMethodResource::getEloquentQuery()->pluck('name')->all(), 'the method order is unchanged');

        // the summary column does not repeat what the two columns show
        $this->assertStringNotContainsString('Econt · to office', $html);

        App::setLocale('bg');
        $bg = html_entity_decode(Livewire::test(ListShippingMethods::class)->html());
        $this->assertStringContainsString('Само адрес', $bg);
    }

    public function test_the_list_reads_the_same_queries_for_3_and_12_grouped_methods_as_before(): void
    {
        $this->actingAsStaff('Administrator');
        $zone = (string) $this->zone('Z', 0)->id();

        for ($i = 1; $i <= 3; $i++) {
            $this->grouped($zone, "Method {$i}", "Courier {$i}", ShippingDeliveryType::OFFICE, $i);
        }
        $three = $this->listReads();

        for ($i = 4; $i <= 12; $i++) {
            $this->grouped($zone, "Method {$i}", "Courier {$i}", ShippingDeliveryType::LOCKER, $i);
        }
        $twelve = $this->listReads();

        fwrite(STDERR, sprintf("\n[query-count] shipping methods list with couriers: 3 methods %d queries, 12 methods %d queries\n", $three, $twelve));
        $this->assertSame($three, $twelve, 'the courier columns add no query per row');
    }

    private function listReads(): int
    {
        $this->app->forgetScopedInstances();
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });

        Livewire::test(ListShippingMethods::class)->assertOk();

        return $count;
    }

    // ---- the summary, the overview and "Try it" -------------------------------------------------------------------

    public function test_the_summary_reader_prints_the_courier_and_the_type_from_the_lang_files(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $reader = app(ShippingMethodSummaryReader::class);

        $office = $this->grouped($zone, 'M', 'Econt', ShippingDeliveryType::OFFICE, 0);
        $onlyCourier = $this->grouped($zone, 'N', 'Econt', null, 1);
        $onlyType = $this->grouped($zone, 'O', null, ShippingDeliveryType::LOCKER, 2);
        $plain = $this->grouped($zone, 'P', null, null, 3);

        $this->assertSame('Econt · to office', $reader->grouping($office));
        $this->assertSame('Econt', $reader->grouping($onlyCourier));
        $this->assertSame('to locker', $reader->grouping($onlyType));
        $this->assertNull($reader->grouping($plain));

        $this->assertSame('Econt · to office; 5.00 €; Pickup point only', $reader->summary($office), 'an office method is pickup-only (stage 6a), which the summary says');
        $this->assertSame('5.00 €; Address only', $reader->summary($plain), 'a method with no courier and no type serves an address only (stage 6d)');
        $this->assertSame('5.00 €; Pickup point only', $reader->summary($office, null, withGrouping: false));

        App::setLocale('bg');
        $this->assertSame('Econt · до офис', $reader->grouping($office));
    }

    public function test_the_overview_shows_the_grouping_in_the_method_sentences(): void
    {
        $zone = (string) $this->zone('Bulgaria', 0)->id();
        $this->grouped($zone, 'Office', 'Econt', ShippingDeliveryType::OFFICE, 0);
        $this->actingAsStaff('Administrator');

        $html = html_entity_decode((string) $this->get(ShippingOverview::getUrl())->assertOk()->getContent());

        $this->assertStringContainsString('Econt · to office; 5.00 €', $html);
    }

    public function test_try_it_shows_the_result_grouped_by_courier_with_the_ungrouped_last(): void
    {
        $zone = (string) $this->zone('Bulgaria', 0)->id();
        $this->grouped($zone, 'To office', 'Econt', ShippingDeliveryType::OFFICE, 0, 400);
        $this->grouped($zone, 'In the shop', null, null, 1, 0);
        $this->grouped($zone, 'To address', 'econt', ShippingDeliveryType::ADDRESS, 2, 700);
        $this->grouped($zone, 'To office', 'Speedy', ShippingDeliveryType::OFFICE, 3, 450);
        $this->actingAsStaff('Administrator');

        $component = Livewire::test(ShippingOverview::class)
            ->set('country', 'BG')->set('settlement', '')->set('postcode', '')->set('destination', 'address')->set('goods', '10.00')
            ->set('lines', [['class' => null, 'quantity' => 1]])
            ->call('run');

        $html = html_entity_decode($component->html());
        $html = substr($html, (int) strpos($html, __('shipping.try_it.result_heading'))); // the result only, not the overview above it
        $positions = [strpos($html, 'Econt</p>'), strpos($html, 'Speedy</p>'), strpos($html, 'Other methods</p>')];

        $this->assertNotContains(false, $positions, 'a heading per courier and one for the rest');
        $this->assertSame($positions, [min($positions), $positions[1], max($positions)], 'Econt, Speedy, then the ungrouped');
        $this->assertLessThan(strpos($html, 'In the shop'), strpos($html, 'Speedy</p>'));
    }

    public function test_try_it_shows_no_group_headings_when_no_method_has_a_courier(): void
    {
        $zone = (string) $this->zone('Bulgaria', 0)->id();
        $this->grouped($zone, 'Flat', null, null, 0, 500);
        $this->actingAsStaff('Administrator');

        $html = html_entity_decode(Livewire::test(ShippingOverview::class)
            ->set('country', 'BG')->set('goods', '10.00')->set('lines', [['class' => null, 'quantity' => 1]])
            ->call('run')->html());

        $this->assertStringNotContainsString('Other methods</p>', $html);
        $this->assertStringContainsString('Flat', $html);
    }

    // ---- money is untouched ---------------------------------------------------------------------------------------

    public function test_the_stored_prices_are_what_the_form_typed_whatever_the_grouping(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->actingAsStaff('Administrator');

        Livewire::test(CreateShippingMethod::class)
            ->fillForm(['zone_id' => $zone, 'name' => 'To locker', 'kind' => 'flat', 'price' => '3,50', 'free_above' => '50', 'courier' => 'BoxNow', 'delivers_to' => 'locker'])
            ->call('create')
            ->assertHasNoFormErrors();

        $row = DB::table('shipping_methods')->first();
        $this->assertSame([350, 5000], [(int) $row->amount_minor, (int) $row->free_above_minor]);
        $this->assertEquals(Money::fromMinorUnits(350, 'EUR'), Money::fromMinorUnits((int) $row->amount_minor, 'EUR'));
    }
}
