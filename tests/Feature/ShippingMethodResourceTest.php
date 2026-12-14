<?php

namespace Tests\Feature;

use App\Filament\NavigationGroup;
use App\Filament\Pages\Help;
use App\Filament\Pages\ShippingOverview;
use App\Filament\Resources\ShippingMethodResource;
use App\Filament\Resources\ShippingMethodResource\Pages\CreateShippingMethod;
use App\Filament\Resources\ShippingMethodResource\Pages\EditShippingMethod;
use App\Filament\Resources\ShippingMethodResource\Pages\ListShippingMethods;
use App\Filament\Resources\ShippingZoneResource;
use App\Filament\Support\HelpLink;
use App\Services\Exceptions\ShippingMethodInvalidException;
use App\Services\PriceDisplayFormatter;
use App\Services\ShippingMethodCopier;
use App\Services\ShippingMethodInput;
use App\Services\ShippingMethodReorderer;
use App\Services\ShippingMethodSummaryReader;
use App\Services\ShippingMethodWriter;
use App\Services\ShippingTester;
use App\Settings\Contracts\SiteSettingsRepository;
use EasyCo\Pricing\DefaultCurrency;
use EasyCo\Pricing\Money;
use EasyCo\Shipping\Contracts\ShippingMethodRepository;
use EasyCo\Shipping\Enums\ShippingClassMode;
use EasyCo\Shipping\Enums\ShippingDeliveryType;
use EasyCo\Shipping\Enums\ShippingDestinationScope;
use EasyCo\Shipping\Enums\ShippingMethodKind;
use EasyCo\Shipping\Persistence\Eloquent\ShippingMethodModel;
use EasyCo\Shipping\Rating\RateLine;
use EasyCo\Shipping\ShippingMethod;
use EasyCo\Staff\Enums\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Concerns\BuildsShippingZones;
use Tests\TestCase;
use Tests\Support\ReadsSelectOptions;

/**
 * Stage 5d (shipping-domain-design.md §12.3.3): the methods screens — who may open them, the list in zone-then-method
 * order with the one-sentence summary, the form by kind, the actions (toggle, move, copy, delete) as service calls, the
 * dialogs' explicit buttons, the help links, and the bounded number of queries.
 */
class ShippingMethodResourceTest extends TestCase
{
    use ReadsSelectOptions;
    use BuildsShippingZones;
    use RefreshDatabase;

    private function model(string $id): ShippingMethodModel
    {
        return ShippingMethodResource::getEloquentQuery()->where('shipping_methods.id', $id)->firstOrFail();
    }

    private function allModels(): Collection
    {
        return ShippingMethodResource::getEloquentQuery()->get();
    }

    // =====================================================================================================
    // Who may open it
    // =====================================================================================================

    public function test_a_guest_is_sent_to_the_login(): void
    {
        $response = $this->get(ShippingMethodResource::getUrl('index'));

        $response->assertRedirect();
        $this->assertStringContainsString('login', (string) $response->headers->get('Location'));
    }

    public function test_administrator_and_manager_may_open_every_page(): void
    {
        $method = $this->method((string) $this->zone('Z', 0)->id());

        foreach (['Administrator', 'Manager'] as $role) {
            $this->actingAsStaff($role);

            $this->get(ShippingMethodResource::getUrl('index'))->assertOk();
            $this->get(ShippingMethodResource::getUrl('create'))->assertOk();
            $this->get(ShippingMethodResource::getUrl('edit', ['record' => $method->id()]))->assertOk();
        }
    }

    public function test_without_shipping_manage_every_page_is_a_403_and_the_item_is_not_in_the_navigation(): void
    {
        $method = $this->method((string) $this->zone('Z', 0)->id());

        foreach ([fn () => $this->actingAsStaff('Product Entry'), fn () => $this->actingAsCustomRole([Permission::ORDER_VIEW, Permission::PRODUCT_VIEW])] as $actAs) {
            $actAs();

            $this->get(ShippingMethodResource::getUrl('index'))->assertForbidden();
            $this->get(ShippingMethodResource::getUrl('create'))->assertForbidden();
            $this->get(ShippingMethodResource::getUrl('edit', ['record' => $method->id()]))->assertForbidden();

            $this->assertFalse(ShippingMethodResource::canAccess());
            $this->assertStringNotContainsString('/admin/shipping-methods', $this->get(Help::getUrl())->assertOk()->getContent());
        }
    }

    public function test_the_navigation_item_is_in_the_shipping_group_after_the_zones_and_costs_no_query(): void
    {
        $this->actingAsStaff('Administrator');

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        $this->assertCount(1, ShippingMethodResource::getNavigationItems());
        $this->assertSame(30, ShippingMethodResource::getNavigationSort());
        $this->assertGreaterThan(ShippingZoneResource::getNavigationSort(), ShippingMethodResource::getNavigationSort());
        $this->assertSame(NavigationGroup::SHIPPING, ShippingMethodResource::getNavigationGroup());
        $this->assertSame(0, $queries, 'the navigation item adds no query to any page');
    }

    public function test_livewire_refuses_to_mount_a_page_without_the_permission(): void
    {
        $method = $this->method((string) $this->zone('Z', 0)->id());
        $this->actingAsStaff('Product Entry');

        Livewire::test(ListShippingMethods::class)->assertForbidden();
        Livewire::test(CreateShippingMethod::class)->assertForbidden();
        Livewire::test(EditShippingMethod::class, ['record' => $method->id()])->assertForbidden();
    }

    public function test_the_pages_expose_no_public_method_that_could_reach_a_service_around_the_check(): void
    {
        $allowed = ['getTitle', 'getSubheading'];

        foreach ([ListShippingMethods::class, CreateShippingMethod::class, EditShippingMethod::class] as $page) {
            $own = array_filter(
                (new \ReflectionClass($page))->getMethods(\ReflectionMethod::IS_PUBLIC),
                static fn (\ReflectionMethod $method): bool => $method->getDeclaringClass()->getName() === $page && ! $method->isStatic(),
            );

            foreach ($own as $method) {
                $this->assertContains($method->getName(), $allowed, "{$page}::{$method->getName()} is a public Livewire method");
            }
        }

        foreach ([ShippingMethodWriter::class, ShippingMethodReorderer::class, ShippingMethodCopier::class] as $service) {
            $this->assertFalse(is_subclass_of($service, Component::class), "{$service} is not a component");
        }
    }

    public function test_a_carrier_method_cannot_be_edited_here_but_can_be_switched_moved_copied_and_deleted(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $carrier = ShippingMethod::create($zone, 'Econt live', ShippingMethodKind::CARRIER, 0, true, null, [], null, 'econt', true);
        app(ShippingMethodRepository::class)->save($carrier);
        $this->actingAsStaff('Administrator');

        $this->get(ShippingMethodResource::getUrl('edit', ['record' => $carrier->id()]))->assertForbidden();

        Livewire::test(ListShippingMethods::class)
            ->assertTableActionHidden('edit_method', $this->model((string) $carrier->id()))
            ->assertTableActionVisible('copy_method', $this->model((string) $carrier->id()))
            ->assertTableActionVisible('delete_method', $this->model((string) $carrier->id()));
    }

    // =====================================================================================================
    // The list
    // =====================================================================================================

    public function test_the_list_shows_zones_in_match_order_then_each_zones_methods_in_their_order(): void
    {
        $second = (string) $this->zone('Second by id, first by order', 0)->id();
        $first = (string) $this->zone('First by id, second by order', 1)->id();
        $this->methodAt($first, 'Z2 later', 5);
        $this->methodAt($first, 'Z2 earlier', 1);
        $this->methodAt($second, 'Z1 only', 0);
        $this->actingAsStaff('Administrator');

        Livewire::test(ListShippingMethods::class)
            ->assertCanSeeTableRecords($this->allModels(), inOrder: true)
            ->assertSeeInOrder(['Z1 only', 'Z2 earlier', 'Z2 later']);
    }

    private function methodAt(string $zoneId, string $name, int $sortOrder): ShippingMethod
    {
        $method = ShippingMethod::create($zoneId, $name, ShippingMethodKind::FLAT, $sortOrder, true, 500);
        app(ShippingMethodRepository::class)->save($method);

        return $method;
    }

    public function test_the_summary_is_the_one_the_reader_builds_and_an_adjust_method_shows_signed_amounts(): void
    {
        $this->shippingClass('heavy', 'Heavy');
        $this->shippingClass('discount', 'Discount');
        $zone = (string) $this->zone('Z', 0)->id();
        $adjust = $this->perClassMethod($zone, 'Adjusting', ['heavy' => 2500, 'discount' => -300], ShippingClassMode::ADJUST, freeAbove: 10000);
        $replace = $this->perClassMethod($zone, 'Replacing', ['heavy' => 3000]);
        $this->actingAsStaff('Administrator');

        $reader = app(ShippingMethodSummaryReader::class);
        $adjustSentence = $reader->summary(app(ShippingMethodRepository::class)->findById((string) $adjust->id()));
        $replaceSentence = $reader->summary(app(ShippingMethodRepository::class)->findById((string) $replace->id()));

        $this->assertStringContainsString('Heavy +25.00', $adjustSentence);
        $this->assertStringContainsString("Discount \u{2212}3.00", $adjustSentence);
        $this->assertStringNotContainsString('+', $replaceSentence);
        $this->assertStringContainsString('Heavy 30.00', $replaceSentence);

        Livewire::test(ListShippingMethods::class)
            ->assertSee($adjustSentence)
            ->assertSee($replaceSentence)
            ->assertSee(__('shipping.methods.modes.adjust'))
            ->assertSee(__('shipping.methods.modes.replace'));
    }

    public function test_the_list_reads_a_fixed_number_of_queries_for_3_and_12_methods(): void
    {
        $this->actingAsStaff('Administrator');
        $this->shippingClass('heavy', 'Heavy');

        for ($i = 1; $i <= 3; $i++) {
            $zone = (string) $this->zone("Zone {$i}", $i - 1)->id();
            $this->perClassMethod($zone, "Method {$i}", ['heavy' => 100 * $i]);
        }

        $three = $this->measure(fn () => Livewire::test(ListShippingMethods::class)->assertOk());

        for ($i = 4; $i <= 12; $i++) {
            $zone = (string) $this->zone("Zone {$i}", $i - 1)->id();
            $this->perClassMethod($zone, "Method {$i}", ['heavy' => 100 * $i]);
        }

        $twelve = $this->measure(fn () => Livewire::test(ListShippingMethods::class)->assertOk());

        fwrite(STDERR, sprintf(
            "\n[query-count] shipping methods list: 3 methods %d shipping reads (methods %d, zones %d, rates %d, classes %d; %d total), 12 methods %d shipping reads (methods %d, zones %d, rates %d, classes %d; %d total)\n",
            $three['shipping'], $three['methods'], $three['zones'], $three['rates'], $three['classes'], $three['total'],
            $twelve['shipping'], $twelve['methods'], $twelve['zones'], $twelve['rates'], $twelve['classes'], $twelve['total'],
        ));

        $this->assertSame($three, $twelve, 'the same queries for 3 and for 12 methods — never per row');
    }

    /** @return array{total: int, shipping: int, methods: int, zones: int, rates: int, classes: int} */
    private function measure(callable $call): array
    {
        $this->app->forgetScopedInstances();
        $counts = ['total' => 0, 'shipping' => 0, 'methods' => 0, 'zones' => 0, 'rates' => 0, 'classes' => 0];

        DB::listen(function ($query) use (&$counts): void {
            $counts['total']++;

            if (str_contains($query->sql, 'shipping_method_class_rates')) {
                $counts['rates']++;
            } elseif (str_contains($query->sql, 'shipping_methods')) {
                $counts['methods']++;
            } elseif (str_contains($query->sql, 'shipping_zones')) {
                $counts['zones']++;
            } elseif (str_contains($query->sql, 'shipping_classes')) {
                $counts['classes']++;
            }
        });

        $call();
        $counts['shipping'] = $counts['methods'] + $counts['zones'] + $counts['rates'] + $counts['classes'];

        return $counts;
    }

    public function test_the_row_actions_have_explicit_labels_in_en_and_bg(): void
    {
        $this->method((string) $this->zone('Z', 0)->id());
        $this->actingAsStaff('Administrator');

        foreach (['en' => ['Actions', 'Edit', 'Copy to zones', 'Delete'], 'bg' => ['Действия', 'Редакция', 'Копирай в зони', 'Изтрий']] as $locale => $labels) {
            App::setLocale($locale);
            $html = Livewire::test(ListShippingMethods::class)->html();

            foreach ($labels as $label) {
                $this->assertStringContainsString($label, $html, "{$locale}: {$label}");
            }
        }
    }

    public function test_the_first_method_of_a_zone_has_no_move_up_and_the_last_no_move_down(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $first = $this->methodAt($zone, 'First', 0);
        $middle = $this->methodAt($zone, 'Middle', 1);
        $last = $this->methodAt($zone, 'Last', 2);
        $this->actingAsStaff('Administrator');

        Livewire::test(ListShippingMethods::class)
            ->assertTableActionHidden('move_up', $this->model((string) $first->id()))
            ->assertTableActionVisible('move_down', $this->model((string) $first->id()))
            ->assertTableActionVisible('move_up', $this->model((string) $middle->id()))
            ->assertTableActionVisible('move_down', $this->model((string) $middle->id()))
            ->assertTableActionVisible('move_up', $this->model((string) $last->id()))
            ->assertTableActionHidden('move_down', $this->model((string) $last->id()));
    }

    public function test_the_filters_narrow_by_zone_and_by_active_state(): void
    {
        $one = (string) $this->zone('One', 0)->id();
        $two = (string) $this->zone('Two', 1)->id();
        $this->methodAt($one, 'In one', 0);
        $off = ShippingMethod::create($two, 'Off in two', ShippingMethodKind::FLAT, 0, false, 500);
        app(ShippingMethodRepository::class)->save($off);
        $this->methodAt($two, 'On in two', 1);
        $this->actingAsStaff('Administrator');

        Livewire::test(ListShippingMethods::class)
            ->filterTable('zone_id', $two)
            ->assertSee('Off in two')->assertSee('On in two')->assertDontSee('In one');

        Livewire::test(ListShippingMethods::class)
            ->filterTable('is_active', false)
            ->assertSee('Off in two')->assertDontSee('On in two')->assertDontSee('In one');
    }

    // =====================================================================================================
    // Toggle, move, copy, delete — each a service call
    // =====================================================================================================

    public function test_the_active_toggle_goes_through_the_service_and_writes_one_audit_entry(): void
    {
        $this->activityLogOn();
        $method = $this->method((string) $this->zone('Z', 0)->id());
        $this->actingAsStaff('Administrator');
        $this->spyOnMethodHooks();

        Livewire::test(ListShippingMethods::class)
            ->call('updateTableColumnState', 'is_active', (string) $method->id(), false);

        $this->assertFalse(app(ShippingMethodRepository::class)->findById((string) $method->id())->isActive());
        $rows = array_values(array_filter($this->methodAuditRows(), fn ($row) => $row->field === 'active'));
        $this->assertCount(1, $rows);
        $this->assertSame('shipping.method.deactivated', $this->hookCalls[0][0]);
    }

    public function test_move_up_and_move_down_change_the_order_through_the_service(): void
    {
        $this->activityLogOn();
        $zone = (string) $this->zone('Z', 0)->id();
        $a = $this->methodAt($zone, 'A', 0);
        $b = $this->methodAt($zone, 'B', 1);
        $this->methodAt($zone, 'C', 2);
        $this->actingAsStaff('Administrator');

        $page = Livewire::test(ListShippingMethods::class);

        $page->callTableAction('move_up', $this->model((string) $b->id()))->assertNotified(__('shipping.methods.notice.moved'));
        $this->assertSame(['B', 'A', 'C'], $this->methodNames($zone));

        $page->callTableAction('move_down', $this->model((string) $a->id()));
        $this->assertSame(['B', 'C', 'A'], $this->methodNames($zone));
        $this->assertSame([0, 1, 2], $this->methodSortOrders($zone));
        $this->assertCount(2, array_filter($this->methodAuditRows(), fn ($row) => $row->field === 'order'));
    }

    public function test_the_delete_dialog_has_explicit_buttons_in_en_and_bg_and_never_the_defaults(): void
    {
        $method = $this->method((string) $this->zone('Z', 0)->id(), 'Gone soon');
        $this->actingAsStaff('Administrator');

        foreach (['en' => ['Delete the method', 'Close'], 'bg' => ['Изтрий метода', 'Затвори']] as $locale => [$submit, $close]) {
            App::setLocale($locale);

            $modal = preg_replace('/\s+/', ' ', Livewire::test(ListShippingMethods::class)
                ->mountTableAction('delete_method', $this->model((string) $method->id()))
                ->getMountedActionModalHtml());

            $this->assertStringContainsString($submit, $modal, $locale);
            $this->assertStringContainsString($close, $modal, $locale);
            $this->assertStringContainsString('Gone soon', $modal);
            $this->assertDoesNotMatchRegularExpression('/>\s*(Изпрати|Откажи|Submit|Cancel|Confirm|Потвърди)\s*</u', $modal, "{$locale}: no default button");
        }
    }

    public function test_deleting_a_method_removes_it_through_the_service(): void
    {
        $method = $this->method((string) $this->zone('Z', 0)->id());
        $this->actingAsStaff('Administrator');
        $this->spyOnMethodHooks();

        Livewire::test(ListShippingMethods::class)
            ->callTableAction('delete_method', $this->model((string) $method->id()))
            ->assertNotified(__('shipping.methods.notice.deleted'));

        $this->assertSame(0, DB::table('shipping_methods')->count());
        $this->assertSame(['shipping.method.deleted'], array_map(fn (array $call): string => $call[0], $this->hookCalls));
        $this->assertCount(1, $this->methodAuditRows());
    }

    public function test_the_copy_dialog_lists_the_other_zones_only_has_explicit_buttons_and_copies_through_the_service(): void
    {
        $source = (string) $this->zone('Source', 0)->id();
        $target = (string) $this->zone('Target', 1)->id();
        $this->zone('Third', 2);
        $method = $this->method($source, 'Econt');
        $this->actingAsStaff('Administrator');

        foreach (['en' => ['Copy the method', 'Close'], 'bg' => ['Копирай метода', 'Затвори']] as $locale => [$submit, $close]) {
            App::setLocale($locale);
            $dialog = Livewire::test(ListShippingMethods::class)
                ->mountTableAction('copy_method', $this->model((string) $method->id()));
            $modal = preg_replace('/\s+/', ' ', $dialog->getMountedActionModalHtml());
            $offered = $this->offeredOptions($dialog, $this->selectKey($dialog, 'mountedActionSchema0', 'zones'));

            $this->assertStringContainsString($submit, $modal, $locale);
            $this->assertStringContainsString($close, $modal, $locale);
            $this->assertSame(['Target', 'Third'], $offered, 'the other zones, and not the source zone');
            $this->assertDoesNotMatchRegularExpression('/>\s*(Изпрати|Откажи|Submit|Cancel)\s*</u', $modal);
            $this->assertStringNotContainsString('Source</option>', $modal, 'the source zone is not offered');
        }

        App::setLocale('en');
        Livewire::test(ListShippingMethods::class)
            ->callTableAction('copy_method', $this->model((string) $method->id()), data: ['zones' => [$target]])
            ->assertNotified();

        $this->assertSame(['Econt'], $this->methodNames($target));
    }

    public function test_a_copy_to_a_zone_with_the_same_method_says_so(): void
    {
        $source = (string) $this->zone('Source', 0)->id();
        $target = (string) $this->zone('Target', 1)->id();
        $this->method($target, 'Econt');
        $method = $this->method($source, 'Econt');
        $this->actingAsStaff('Administrator');

        Livewire::test(ListShippingMethods::class)
            ->callTableAction('copy_method', $this->model((string) $method->id()), data: ['zones' => [$target]])
            ->assertNotified(trans_choice('shipping.methods.copy.done', 1, ['count' => 1]));

        $this->assertSame(['Econt', 'Econt'], $this->methodNames($target));
    }

    // =====================================================================================================
    // The forms
    // =====================================================================================================

    public function test_the_fields_show_and_hide_with_the_kind(): void
    {
        $this->zone('Z', 0);
        $this->actingAsStaff('Administrator');
        $page = Livewire::test(CreateShippingMethod::class);

        $visible = [
            'flat' => ['price', 'free_above'],
            'free' => [],
            'per_class' => ['price', 'free_above', 'class_mode'],
        ];

        foreach ($visible as $kind => $shown) {
            $page->fillForm(['kind' => $kind]);

            foreach (['price', 'free_above', 'class_mode', 'carrier_code'] as $field) {
                in_array($field, $shown, true)
                    ? $page->assertFormFieldIsVisible($field)
                    : $page->assertFormFieldIsHidden($field);
            }
        }
    }

    public function test_the_kind_select_offers_no_carrier_while_none_is_enabled(): void
    {
        $this->zone('Z', 0);
        $this->actingAsStaff('Administrator');

        $html = Livewire::test(CreateShippingMethod::class)->html();

        $this->assertStringContainsString(__('shipping.methods.kinds.per_class'), $html);
        $this->assertStringNotContainsString('value="carrier"', $html);

        Livewire::test(CreateShippingMethod::class)
            ->fillForm(['name' => 'Sneaky', 'kind' => 'carrier', 'zone_id' => (string) DB::table('shipping_zones')->value('id')])
            ->call('create')
            ->assertHasFormErrors(['kind']);
        $this->assertSame(0, DB::table('shipping_methods')->count());
    }

    public function test_an_installed_courier_is_offered_only_while_it_is_enabled(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->actingAsStaff('Administrator');
        $settings = app(SiteSettingsRepository::class);

        $this->assertStringNotContainsString('value="carrier"', Livewire::test(CreateShippingMethod::class)->html(), 'BOX NOW is installed but off');

        $settings->set('couriers.boxnow.enabled', '1');
        $this->assertStringContainsString('value="carrier"', Livewire::test(CreateShippingMethod::class)->html(), 'enabled: offered');

        // The write path refuses the installed courier's code while it is off, and accepts it while it is on.
        Livewire::test(CreateShippingMethod::class)
            ->fillForm(['name' => 'BOX NOW', 'kind' => 'carrier', 'carrier_code' => 'boxnow', 'zone_id' => $zone])
            ->call('create')
            ->assertHasNoFormErrors();

        $settings->forget('couriers.boxnow.enabled');
        $this->assertStringNotContainsString('value="carrier"', Livewire::test(CreateShippingMethod::class)->html(), 'disabled again: gone');

        Livewire::test(CreateShippingMethod::class)
            ->fillForm(['name' => 'BOX NOW 2', 'kind' => 'carrier', 'carrier_code' => 'boxnow', 'zone_id' => $zone])
            ->call('create')
            ->assertHasFormErrors();
        $this->assertSame(1, DB::table('shipping_methods')->count(), 'only the one made while it was enabled');
    }

    public function test_a_flat_method_can_name_an_enabled_courier_whose_points_it_offers(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->actingAsStaff('Administrator');
        $settings = app(SiteSettingsRepository::class);

        // nothing enabled: no Select
        Livewire::test(CreateShippingMethod::class)->fillForm(['kind' => 'flat', 'delivers_to' => 'locker'])->assertFormFieldIsHidden('carrier_code');

        $settings->set('couriers.boxnow.enabled', '1');

        // only the ENABLED courier is a choice (Econt and Speedy are installed but off)
        $this->assertSame(['boxnow' => 'BOX NOW'], ShippingMethodResource::pickupCarrierOptions());

        $page = Livewire::test(CreateShippingMethod::class)->fillForm(['kind' => 'flat', 'delivers_to' => 'locker'])->assertFormFieldIsVisible('carrier_code');
        $page->fillForm(['zone_id' => $zone, 'name' => 'BOX NOW locker', 'kind' => 'flat', 'price' => '3', 'delivers_to' => 'locker', 'carrier_code' => 'boxnow'])->call('create')->assertHasNoFormErrors();

        $stored = DB::table('shipping_methods')->first();
        $this->assertSame(['flat', 'boxnow'], [$stored->kind, $stored->carrier_code], 'a FLAT method with a courier, no live price');
        $this->assertSame(300, (int) $stored->amount_minor);

        // an address-only method has no courier to name: no Select, so a value forced into the form never reaches the writer ...
        Livewire::test(CreateShippingMethod::class)->fillForm(['kind' => 'flat', 'delivers_to' => 'address'])->assertFormFieldIsHidden('carrier_code');
        Livewire::test(CreateShippingMethod::class)
            ->fillForm(['zone_id' => $zone, 'name' => 'Home', 'kind' => 'flat', 'price' => '3', 'delivers_to' => 'address', 'carrier_code' => 'boxnow'])
            ->call('create');
        $this->assertNull(DB::table('shipping_methods')->where('name', 'Home')->value('carrier_code'));

        // ... and the writer refuses it all the same
        try {
            app(ShippingMethodWriter::class)->create($zone, new ShippingMethodInput(name: 'Home 2', kind: 'flat', price: Money::fromDecimal('3.00', 'EUR'), carrierCode: 'boxnow', destinationScope: 'address'));
            $this->fail('an address-only method must not name a courier');
        } catch (ShippingMethodInvalidException $e) {
            $this->assertSame([__('shipping.methods.errors.carrier_needs_pickup')], $e->errors['carrier_code']);
        }
    }

    public function test_editing_a_method_whose_courier_is_now_disabled_keeps_the_link(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->actingAsStaff('Administrator');
        $settings = app(SiteSettingsRepository::class);
        $settings->set('couriers.boxnow.enabled', '1');
        $writer = app(ShippingMethodWriter::class);
        $input = fn (string $price, ?string $code, string $kind = 'flat') => new \App\Services\ShippingMethodInput(name: 'To point', kind: $kind, price: $kind === 'flat' ? \EasyCo\Pricing\Money::fromDecimal($price, 'EUR') : null, carrierCode: $code, destinationScope: 'pickup');
        $id = (string) $writer->create($zone, $input('3.00', 'boxnow'))->id();
        // the courier is switched off: the edit saves, the link stays, the picker is off
        $settings->set('couriers.boxnow.enabled', '0');
        $writer->update($id, $input('4.00', 'boxnow'));
        $this->assertSame(['boxnow', 400], [DB::table('shipping_methods')->where('id', $id)->value('carrier_code'), (int) DB::table('shipping_methods')->where('id', $id)->value('amount_minor')]);

        // the form still shows it, as the current option
        $this->assertSame(['boxnow' => 'BOX NOW ('.__('couriers.common.disabled_suffix').')'], ShippingMethodResource::pickupCarrierOptions('boxnow'));
        $this->assertSame([], ShippingMethodResource::pickupCarrierOptions());

        // another disabled courier is still refused, and so is a code that was not there before
        $settings->set('couriers.econt.enabled', '0');
        foreach (['econt', 'speedy'] as $other) {
            try {
                $writer->update($id, $input('4.00', $other));
                $this->fail('a changed code needs an enabled courier');
            } catch (\App\Services\Exceptions\ShippingMethodInvalidException $e) {
                $this->assertSame([__('shipping.methods.errors.carrier_not_enabled')], $e->errors['carrier_code']);
            }
        }
        $this->assertSame('boxnow', DB::table('shipping_methods')->where('id', $id)->value('carrier_code'));

        $settings->set('couriers.boxnow.enabled', '1');

        // a CARRIER method keeps the COUR-1a.1 rule: a disabled courier is refused on update too
        $carrierId = (string) $writer->create($zone, new \App\Services\ShippingMethodInput(name: 'Live', kind: 'carrier', carrierCode: 'boxnow', requiresPickupPoint: true))->id();
        $settings->set('couriers.boxnow.enabled', '0');
        $this->expectException(\App\Services\Exceptions\ShippingMethodInvalidException::class);
        $writer->update($carrierId, new \App\Services\ShippingMethodInput(name: 'Live 2', kind: 'carrier', carrierCode: 'boxnow', requiresPickupPoint: true));
    }

    public function test_a_disabled_or_unknown_courier_is_refused_on_a_flat_method_with_the_same_message_as_for_a_carrier_method(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $writer = app(ShippingMethodWriter::class);
        $input = fn (string $code) => new ShippingMethodInput(name: 'To point', kind: 'flat', active: true, price: Money::fromDecimal('3.00', 'EUR'), carrierCode: $code, destinationScope: 'pickup');
        $messageOf = function (string $code) use ($writer, $zone, $input): array {
            try {
                $writer->create($zone, $input($code));
            } catch (ShippingMethodInvalidException $e) {
                return $e->errors['carrier_code'] ?? [];
            }

            return [];
        };

        $this->assertSame([__('shipping.methods.errors.carrier_not_enabled')], $messageOf('boxnow'), 'installed but off');
        $this->assertSame([__('shipping.methods.errors.carrier_unknown')], $messageOf('nobody'), 'not an installed courier');
        $this->assertSame([__('shipping.methods.errors.carrier_invalid')], $messageOf('Not A Code'));
        $this->assertSame(0, DB::table('shipping_methods')->count());

        app(SiteSettingsRepository::class)->set('couriers.boxnow.enabled', '1');
        $this->assertSame([], $messageOf('boxnow'));
        $this->assertSame('boxnow', DB::table('shipping_methods')->value('carrier_code'));
    }

    public function test_creating_a_flat_and_an_adjusting_method_through_the_form(): void
    {
        $this->shippingClass('heavy', 'Heavy');
        $this->shippingClass('discount', 'Discount');
        $zone = (string) $this->zone('Z', 0)->id();
        $this->actingAsStaff('Administrator');

        Livewire::test(CreateShippingMethod::class)
            ->fillForm(['zone_id' => $zone, 'name' => 'Econt', 'kind' => 'flat', 'price' => '4,50', 'free_above' => '100'])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified(__('shipping.methods.notice.created'));

        Livewire::test(CreateShippingMethod::class)
            ->fillForm([
                'zone_id' => $zone, 'name' => 'Adjusting', 'kind' => 'per_class', 'price' => '5', 'class_mode' => 'adjust',
                'rates' => ['heavy' => '25', 'discount' => '-3'], 'delivers_to' => 'pickup',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        [$flat, $adjust] = app(ShippingMethodRepository::class)->forZone($zone);

        $this->assertSame(450, $flat->amountMinor());
        $this->assertSame(10000, $flat->freeAboveMinor());
        $this->assertSame(0, $flat->sortOrder());
        $this->assertSame(ShippingClassMode::ADJUST, $adjust->classMode());
        $this->assertSame(['discount' => -300, 'heavy' => 2500], $adjust->classRates());
        $this->assertSame(1, $adjust->sortOrder(), 'appended');
        $this->assertTrue($adjust->requiresPickupPoint());
    }

    public function test_service_and_form_refusals_land_on_the_right_field_and_write_nothing(): void
    {
        $this->shippingClass('heavy', 'Heavy');
        $zone = (string) $this->zone('Z', 0)->id();
        $this->actingAsStaff('Administrator');
        $base = ['zone_id' => $zone, 'name' => 'X', 'kind' => 'flat', 'price' => '5'];

        foreach ([
            'name_overlong' => [['name' => str_repeat('я', 256)], 'name'],
            'name_control' => [['name' => "Bad\nname"], 'name'],
            'price_missing' => [['price' => ''], 'price'],
            'price_30_digits' => [['price' => str_repeat('9', 30)], 'price'],
            'price_10_integer_digits' => [['price' => '1000000000.00'], 'price'],
            'price_negative' => [['price' => '-5'], 'price'],
            'price_not_numeric' => [['price' => 'abc'], 'price'],
            'free_above_not_numeric' => [['free_above' => 'lots'], 'free_above'],
            'class_amount_not_numeric' => [['kind' => 'per_class', 'rates' => ['heavy' => 'x']], 'rates.heavy'],
            'class_amount_negative_in_replace' => [['kind' => 'per_class', 'class_mode' => 'replace', 'rates' => ['heavy' => '-5']], 'class_mode'],
        ] as $label => [$override, $field]) {
            try {
                Livewire::test(CreateShippingMethod::class)
                    ->fillForm(array_merge($base, $override))
                    ->call('create')
                    ->assertHasFormErrors([$field]);
            } catch (AssertionFailedError $failure) {
                $this->fail("{$label}: no error on {$field} — ".$failure->getMessage());
            }
        }

        $this->assertSame(0, DB::table('shipping_methods')->count());
    }

    public function test_a_class_that_is_not_a_field_of_the_form_cannot_be_smuggled_in(): void
    {
        $this->shippingClass('heavy', 'Heavy');
        $zone = (string) $this->zone('Z', 0)->id();
        $this->actingAsStaff('Administrator');

        // The form only carries a field per EXISTING class: a state key for an unknown class is dropped before the service
        // sees it (the service's own unknown-class refusal is covered in ShippingMethodWriterTest).
        Livewire::test(CreateShippingMethod::class)
            ->fillForm(['zone_id' => $zone, 'name' => 'X', 'kind' => 'per_class', 'price' => '5', 'rates' => ['heavy' => '1', 'ghost' => '9']])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(['heavy' => 100], app(ShippingMethodRepository::class)->forZone($zone)[0]->classRates());
    }

    public function test_editing_a_method_fills_the_form_round_trips_it_and_keeps_its_place_and_zone(): void
    {
        $this->shippingClass('heavy', 'Heavy');
        $zone = (string) $this->zone('Z', 0)->id();
        $this->methodAt($zone, 'First', 0);
        $method = $this->perClassMethod($zone, 'Second', ['heavy' => 3000], base: 500, freeAbove: 9000);
        $this->methodAt($zone, 'Third', 2);
        $ordersBefore = $this->methodSortOrders($zone);
        $this->actingAsStaff('Administrator');

        Livewire::test(EditShippingMethod::class, ['record' => $method->id()])
            ->assertFormSet(['name' => 'Second', 'kind' => 'per_class', 'price' => '5.00', 'free_above' => '90.00', 'class_mode' => 'replace', 'rates' => ['heavy' => '30.00']])
            ->fillForm(['name' => 'Second renamed', 'class_mode' => 'adjust', 'rates' => ['heavy' => '-2.5'], 'is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified(__('shipping.methods.notice.updated'));

        $stored = app(ShippingMethodRepository::class)->findById((string) $method->id());

        $this->assertSame('Second renamed', $stored->name());
        $this->assertSame(ShippingClassMode::ADJUST, $stored->classMode());
        $this->assertSame(['heavy' => -250], $stored->classRates());
        $this->assertFalse($stored->isActive());
        $this->assertSame($zone, $stored->zoneId());
        $this->assertSame(['First', 'Second renamed', 'Third'], $this->methodNames($zone));
        $this->assertSame($ordersBefore, $this->methodSortOrders($zone), 'an edit never rewrites the order');
    }

    public function test_the_zone_is_read_only_on_edit_with_a_fact_line(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $other = (string) $this->zone('Other', 1)->id();
        $method = $this->method($zone);
        $this->actingAsStaff('Administrator');

        $page = Livewire::test(EditShippingMethod::class, ['record' => $method->id()]);

        $page->assertSee(__('shipping.methods.facts.zone_fixed'));
        $page->fillForm(['zone_id' => $other])->call('save');

        $this->assertSame($zone, app(ShippingMethodRepository::class)->findById((string) $method->id())->zoneId(), 'a method never changes zone');
    }

    public function test_the_class_mode_fact_lines_and_the_free_above_sentence_show_in_both_languages(): void
    {
        $this->shippingClass('heavy', 'Heavy');
        $this->zone('Z', 0);
        $this->actingAsStaff('Administrator');

        foreach (['en', 'bg'] as $locale) {
            App::setLocale($locale);

            $page = Livewire::test(CreateShippingMethod::class)->fillForm(['kind' => 'per_class', 'class_mode' => 'replace', 'free_above' => '100']);
            $page->assertSee(__('shipping.methods.facts.mode_replace'));
            $page->assertSee(__('shipping.methods.facts.free_above', ['amount' => app(PriceDisplayFormatter::class)->format('100.00', DefaultCurrency::get())]));
            $page->assertSee(__('shipping.methods.facts.kind_clears'));

            $page->fillForm(['class_mode' => 'adjust'])->assertSee(__('shipping.methods.facts.mode_adjust'));
        }
    }

    // =====================================================================================================
    // "Free shipping applies to" (stage 5g-3, shipping-domain-design.md 9.3.8)
    // =====================================================================================================

    /** @return list<string> the box's option keys as the FORM itself has them right now */
    private function freeDestinationOptionsOf(Testable $page): array
    {
        return (function (): array {
            return array_keys((array) $this->form->getComponent('free_destinations')->getOptions());
        })->call($page->instance());
    }

    /** A create form with a threshold and the box in its ordinary state. */
    private function freeDestinationsForm(array $state = []): Testable
    {
        $this->zone('Z', 0);
        $this->actingAsStaff('Administrator');

        return Livewire::test(CreateShippingMethod::class)
            ->fillForm(array_merge(['kind' => 'flat', 'free_above' => '100'], $state));
    }

    public function test_the_free_destination_options_are_exactly_the_kinds_the_chosen_delivers_to_serves(): void
    {
        // The mapping itself, through the domain's own matrix: address only -> one box, office or locker -> two,
        // office only -> one, locker only -> one, any -> three (design 9.3.8).
        $this->assertSame(['address'], array_keys(ShippingMethodResource::freeDestinationOptions('address')));
        $this->assertSame(['office', 'locker'], array_keys(ShippingMethodResource::freeDestinationOptions('pickup')));
        $this->assertSame(['office'], array_keys(ShippingMethodResource::freeDestinationOptions('office')));
        $this->assertSame(['locker'], array_keys(ShippingMethodResource::freeDestinationOptions('locker')));
        $this->assertSame(['address', 'office', 'locker'], array_keys(ShippingMethodResource::freeDestinationOptions('any')));

        App::setLocale('en');
        $page = $this->freeDestinationsForm();

        // LIVE: the boxes follow "Delivers to" there and then.
        $this->assertSame(['address', 'office', 'locker'], $this->freeDestinationOptionsOf($page));

        $page->set('data.delivers_to', 'address');
        $this->assertSame(['address'], $this->freeDestinationOptionsOf($page));

        $page->set('data.delivers_to', 'office');
        $this->assertSame(['office'], $this->freeDestinationOptionsOf($page));

        $page->set('data.delivers_to', 'pickup');
        $this->assertSame(['office', 'locker'], $this->freeDestinationOptionsOf($page));

        // The three option labels in both languages.
        $this->assertSame(['Address', 'Office', 'Locker'], array_values(ShippingMethodResource::freeDestinationOptions('any')));

        App::setLocale('bg');
        $this->assertSame(['Адрес', 'Офис', 'Автомат'], array_values(ShippingMethodResource::freeDestinationOptions('any')));
    }

    public function test_the_box_shows_only_for_a_flat_or_per_class_method_with_a_positive_threshold(): void
    {
        $this->zone('Z', 0);
        $this->actingAsStaff('Administrator');

        $page = Livewire::test(CreateShippingMethod::class);

        $page->assertFormFieldIsHidden('free_destinations');
        $page->fillForm(['kind' => 'flat'])->assertFormFieldIsHidden('free_destinations');
        // 0 is not a threshold...
        $page->fillForm(['free_above' => '0'])->assertFormFieldIsHidden('free_destinations');
        $page->fillForm(['free_above' => '100'])->assertFormFieldIsVisible('free_destinations');
        $page->fillForm(['kind' => 'per_class'])->assertFormFieldIsVisible('free_destinations');
        // ...and neither FREE nor CARRIER ever shows the box.
        $page->fillForm(['kind' => 'free'])->assertFormFieldIsHidden('free_destinations');
        $page->fillForm(['kind' => 'carrier'])->assertFormFieldIsHidden('free_destinations');
        $page->fillForm(['kind' => 'flat', 'free_above' => ''])->assertFormFieldIsHidden('free_destinations');
    }

    public function test_a_new_method_starts_with_the_owners_free_set_for_what_it_serves(): void
    {
        App::setLocale('en');
        $page = $this->freeDestinationsForm();

        // office + locker within what is served (the owner's default), else the served kinds themselves.
        $page->assertFormSet(['free_destinations' => ['office', 'locker']]);

        foreach (['address' => ['address'], 'pickup' => ['office', 'locker'], 'office' => ['office'], 'locker' => ['locker']] as $deliversTo => $expected) {
            $page->set('data.delivers_to', $deliversTo);
            $page->assertFormSet(['free_destinations' => $expected]);
        }
    }

    public function test_changing_delivers_to_keeps_the_ticks_that_are_still_served(): void
    {
        App::setLocale('en');
        $page = $this->freeDestinationsForm();

        $page->set('data.free_destinations', ['address', 'locker']);
        $page->set('data.delivers_to', 'pickup');
        $page->assertFormSet(['free_destinations' => ['locker']]);

        // Nothing survives -> the owner's default for the kinds the new pair serves.
        $page->set('data.delivers_to', 'address');
        $page->assertFormSet(['free_destinations' => ['address']]);

        $page->set('data.free_destinations', ['office']);
        $page->set('data.delivers_to', 'office');
        $page->assertFormSet(['free_destinations' => ['office']]);
    }

    public function test_a_threshold_with_nothing_ticked_is_the_fields_error_in_both_languages_and_writes_nothing(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->actingAsStaff('Administrator');

        foreach (['en', 'bg'] as $locale) {
            App::setLocale($locale);

            // The form's OWN sentence, not the writer's generic net: the same field would also carry
            // "This value is not accepted." if inputFrom() let an empty set through to the entity.
            Livewire::test(CreateShippingMethod::class)
                ->fillForm(['zone_id' => $zone, 'name' => 'Nothing free', 'kind' => 'flat', 'price' => '5', 'free_above' => '100', 'free_destinations' => []])
                ->call('create')
                ->assertHasFormErrors(['free_destinations' => __('shipping.methods.errors.free_destinations_required')]);
        }

        $this->assertSame(0, DB::table('shipping_methods')->count(), 'nothing was written');

        App::setLocale('en');
        $this->assertSame('Choose at least one kind of delivery the free shipping applies to.', __('shipping.methods.errors.free_destinations_required'));

        App::setLocale('bg');
        $this->assertSame('Изберете поне един вид доставка, за който е безплатна над прага.', __('shipping.methods.errors.free_destinations_required'));
    }

    public function test_the_form_stores_exactly_the_ticked_kinds_and_an_update_that_cannot_show_the_box_keeps_them(): void
    {
        $zone = (string) $this->zone('Z', 0)->id();
        $this->actingAsStaff('Administrator');
        App::setLocale('en');

        Livewire::test(CreateShippingMethod::class)
            ->fillForm([
                'zone_id' => $zone, 'name' => 'Locker only', 'kind' => 'flat', 'price' => '5',
                'free_above' => '60', 'delivers_to' => 'any', 'free_destinations' => ['locker'],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $stored = app(ShippingMethodRepository::class)->forZone($zone)[0];
        $this->assertSame([ShippingDeliveryType::LOCKER], $stored->freeDestinations(), 'exactly the ticked kind, read back through the repository');

        // An update that leaves the box HIDDEN (the threshold cleared) sends no set at all: the stored one stays.
        Livewire::test(EditShippingMethod::class, ['record' => $stored->id()])
            ->fillForm(['free_above' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $reloaded = app(ShippingMethodRepository::class)->findById((string) $stored->id());
        $this->assertNull($reloaded->freeAboveMinor());
        $this->assertSame([ShippingDeliveryType::LOCKER], $reloaded->freeDestinations(), 'the box was hidden, so the stored set stays');

        // And the form shows exactly the stored set once the box is shown again.
        Livewire::test(EditShippingMethod::class, ['record' => $stored->id()])
            ->fillForm(['free_above' => '60'])
            ->assertFormSet(['free_destinations' => ['locker']]);
    }

    public function test_the_free_destination_fact_line_names_the_kinds_and_who_keeps_paying(): void
    {
        $amount = app(PriceDisplayFormatter::class)->format('100.00', DefaultCurrency::get());

        App::setLocale('en');
        $page = $this->freeDestinationsForm();

        // Every SERVED kind is free: one sentence, no "others".
        $page->set('data.free_destinations', ['address', 'office', 'locker']);
        $page->assertSeeText(__('shipping.methods.facts.free_destinations', ['amount' => $amount, 'kinds' => 'address, office, locker']));
        $page->assertDontSeeText(__('shipping.methods.facts.free_destinations_others', ['others' => 'address']));

        // The default set (office + locker) leaves the address out: the second sentence names it, live.
        $page->set('data.free_destinations', ['office', 'locker']);
        $page->assertSeeText(
            __('shipping.methods.facts.free_destinations', ['amount' => $amount, 'kinds' => 'office, locker']).' '
            .__('shipping.methods.facts.free_destinations_others', ['others' => 'address']),
        );

        // ...and the same sentences in Bulgarian (the drafts the owner approves live in the lang file only).
        App::setLocale('bg');
        $bgPage = $this->freeDestinationsForm(['free_destinations' => ['office']]);
        $bgPage->assertSeeText('Безплатна доставка над '.$amount.' важи за: офис. За адрес, автомат се плаща обичайната цена.');
    }

    public function test_the_copy_action_carries_the_free_set_to_the_target_zone(): void
    {
        $source = (string) $this->zone('Source', 0)->id();
        $target = (string) $this->zone('Target', 1)->id();
        $method = ShippingMethod::create($source, 'Econt', ShippingMethodKind::FLAT, 0, true, 500, [], 6000, null, false, ShippingClassMode::REPLACE, null, null, ShippingDestinationScope::ANY, [ShippingDeliveryType::OFFICE, ShippingDeliveryType::LOCKER]);
        app(ShippingMethodRepository::class)->save($method);
        $this->actingAsStaff('Administrator');

        Livewire::test(ListShippingMethods::class)
            ->callTableAction('copy_method', $this->model((string) $method->id()), data: ['zones' => [$target]])
            ->assertNotified();

        $copy = app(ShippingMethodRepository::class)->forZone($target)[0];
        $this->assertSame([ShippingDeliveryType::OFFICE, ShippingDeliveryType::LOCKER], $copy->freeDestinations());
        $this->assertSame([ShippingDeliveryType::OFFICE, ShippingDeliveryType::LOCKER], $copy->effectiveFreeDestinations());
    }

    public function test_with_no_classes_the_form_says_so(): void
    {
        $this->zone('Z', 0);
        $this->actingAsStaff('Administrator');

        Livewire::test(CreateShippingMethod::class)
            ->fillForm(['kind' => 'per_class'])
            ->assertSee(__('shipping.methods.facts.no_classes'));
    }

    public function test_switching_replace_to_adjust_with_class_amounts_asks_to_confirm_with_explicit_buttons(): void
    {
        $this->shippingClass('heavy', 'Heavy');
        $zone = (string) $this->zone('Z', 0)->id();
        $method = $this->perClassMethod($zone, 'Priced', ['heavy' => 3000]);
        $this->actingAsStaff('Administrator');

        $page = Livewire::test(EditShippingMethod::class, ['record' => $method->id()]);
        $asks = fn (): bool => (function () {
            return $this->switchesToAdjustments();
        })->call($page->instance());

        $this->assertFalse($asks(), 'still replace: nothing to confirm');

        $page->fillForm(['class_mode' => 'adjust']);
        $this->assertTrue($asks(), 'replace -> adjust with a non-zero amount asks');

        $page->fillForm(['rates' => ['heavy' => '0']]);
        $this->assertFalse($asks(), 'all amounts zero or empty: nothing to confirm');

        foreach (['en' => ['Switch to adjustments', 'Back to the form'], 'bg' => ['Превключи към корекции', 'Назад към формата']] as $locale => [$submit, $cancel]) {
            App::setLocale($locale);
            $action = (function () {
                return $this->getSaveFormAction();
            })->call(Livewire::test(EditShippingMethod::class, ['record' => $method->id()])->instance());

            $this->assertSame($submit, $action->getModalSubmitActionLabel());
            $this->assertSame($cancel, $action->getModalCancelActionLabel());
        }
    }

    public function test_an_adjust_method_going_back_or_an_unchanged_mode_never_asks(): void
    {
        $this->shippingClass('heavy', 'Heavy');
        $zone = (string) $this->zone('Z', 0)->id();
        $method = $this->perClassMethod($zone, 'Adjusting', ['heavy' => 300], ShippingClassMode::ADJUST);
        $this->actingAsStaff('Administrator');

        $page = Livewire::test(EditShippingMethod::class, ['record' => $method->id()]);
        $asks = fn (): bool => (function () {
            return $this->switchesToAdjustments();
        })->call($page->instance());

        $this->assertFalse($asks());
        $page->fillForm(['class_mode' => 'replace']);
        $this->assertFalse($asks());
    }

    public function test_the_edit_page_reads_a_fixed_number_of_shipping_rows(): void
    {
        $this->shippingClass('heavy', 'Heavy');
        $zone = (string) $this->zone('Z', 0)->id();
        $method = $this->perClassMethod($zone, 'Priced', ['heavy' => 3000]);
        $this->actingAsStaff('Administrator');

        $counts = $this->measure(fn () => Livewire::test(EditShippingMethod::class, ['record' => $method->id()])->assertOk());

        fwrite(STDERR, sprintf(
            "\n[query-count] shipping method edit page: %d shipping reads (methods %d, zones %d, rates %d, classes %d; %d total)\n",
            $counts['shipping'], $counts['methods'], $counts['zones'], $counts['rates'], $counts['classes'], $counts['total'],
        ));

        $this->assertLessThanOrEqual(2, $counts['rates'], 'the class amounts are read in one query, never per class');
        $this->assertLessThanOrEqual(3, $counts['methods']);
    }

    // =====================================================================================================
    // Escaping, help links, the overview
    // =====================================================================================================

    public function test_method_and_zone_names_are_escaped_on_the_list(): void
    {
        $zone = (string) $this->zone('<i>Zone</i>', 0)->id();
        $this->method($zone, '<script>alert(1)</script> & <b>bold</b>');
        $this->actingAsStaff('Administrator');

        $html = Livewire::test(ListShippingMethods::class)->html();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);
        $this->assertStringNotContainsString('<i>Zone</i>', $html);
    }

    public function test_the_form_and_the_list_link_to_help_anchors_that_exist_in_both_shipping_help_files(): void
    {
        $zone = $this->zone('Z', 0);
        $method = $this->method((string) $zone->id());
        $this->actingAsStaff('Administrator');

        $form = Livewire::test(CreateShippingMethod::class)->html();
        $edit = Livewire::test(EditShippingMethod::class, ['record' => $method->id()])->html();
        $list = Livewire::test(ListShippingMethods::class)->html();

        foreach (['method_editor', 'method_kinds', 'class_mode', 'method_copy'] as $anchor) {
            $this->assertStringContainsString('/admin/help/shipping#'.HelpLink::anchor($anchor), $form, $anchor);
            $this->assertStringContainsString('/admin/help/shipping#'.HelpLink::anchor($anchor), $edit, $anchor);

            foreach (['en', 'bg'] as $locale) {
                $markdown = (string) file_get_contents(resource_path("help/{$locale}/shipping.md"));
                $this->assertStringContainsString('{#'.HelpLink::anchor($anchor).'}', $markdown, "{$locale}: {$anchor}");
            }
        }

        $this->assertStringContainsString('/admin/help/shipping#action-method-editor', $list);

        foreach ([$form, $edit, $list] as $html) {
            preg_match_all('/<a\s[^>]*href="[^"]*help\/shipping#([a-z0-9-]+)"[^>]*>/', $html, $links, PREG_SET_ORDER);
            $this->assertNotEmpty($links);

            foreach ($links as $link) {
                $this->assertStringContainsString('target="_blank"', $link[0]);
                $this->assertStringContainsString('rel="noopener noreferrer"', $link[0]);
            }
        }

        // The copy dialog links to its own anchor too.
        $modal = Livewire::test(ListShippingMethods::class)->mountTableAction('copy_method', $this->model((string) $method->id()))->getMountedActionModalHtml();
        $this->assertStringContainsString('/admin/help/shipping#action-method-copy', $modal);
    }

    public function test_the_overview_links_to_the_methods_list_and_its_try_it_names_the_class_mode(): void
    {
        $this->shippingClass('heavy', 'Heavy');
        $this->shippingClass('discount', 'Discount');
        $zone = (string) $this->zone('Bulgaria', 0)->id();
        $this->perClassMethod($zone, 'Adjusting', ['heavy' => 2500, 'discount' => -300], ShippingClassMode::ADJUST);
        $this->perClassMethod($zone, 'Replacing', ['heavy' => 3000]);
        $this->method($zone, 'Plain flat');
        $this->actingAsStaff('Administrator');

        $overview = $this->get(ShippingOverview::getUrl())->assertOk()->getContent();
        $this->assertStringContainsString('href="'.ShippingMethodResource::getUrl('index').'"', $overview);
        $this->assertStringContainsString('Edit methods', $overview);

        $result = Livewire::test(ShippingOverview::class)
            ->set('country', 'BG')->set('goods', '10.00')
            ->set('lines', [['class' => 'heavy', 'quantity' => 1], ['class' => 'discount', 'quantity' => 1]])
            ->call('run')
            ->html();

        $this->assertStringContainsString(e(__('shipping.class_mode.adjust')), $result);
        $this->assertStringContainsString(e(__('shipping.class_mode.replace')), $result);
        $this->assertStringContainsString(e('Price: '), $result);

        App::setLocale('bg');
        $this->assertSame('Редакция на методите', __('shipping.overview.edit_methods'));
    }

    public function test_the_adjust_price_the_try_it_shows_is_the_real_calculators(): void
    {
        $this->shippingClass('heavy', 'Heavy');
        $this->shippingClass('discount', 'Discount');
        $zone = (string) $this->zone('Bulgaria', 0)->id();
        $this->perClassMethod($zone, 'Adjusting', ['heavy' => 2500, 'discount' => -300], ShippingClassMode::ADJUST);
        $this->actingAsStaff('Administrator');

        $result = app(ShippingTester::class)->run('BG', null, null, false, 1000, [
            new RateLine('heavy', 1), new RateLine('discount', 1), new RateLine(null, 1),
        ]);

        $this->assertSame(2700, $result->methods[0]->amountMinor, 'base 5.00 + 25.00 − 3.00 = 27.00, the owner\'s example');
        $this->assertSame('adjust', $result->methods[0]->classMode);
    }
}
