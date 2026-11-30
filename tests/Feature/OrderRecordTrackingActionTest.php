<?php

namespace Tests\Feature;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\StaffPanelUser;
use App\Services\OrderTrackingRecorder;
use DateTimeImmutable;
use Filament\Actions\Testing\TestAction;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Contracts\TrackingLink;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Role;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\TestCase;

/**
 * COUR-3a.1 (courier-integration-design.md §15.7): the manual «Номер на товарителница» action on the admin order view, and the number shown as a link
 * when the order's courier has a public tracking page (plain text otherwise). The action goes through OrderTrackingRecorder and creates no shipment.
 */
class OrderRecordTrackingActionTest extends TestCase
{
    use BuildsRefundableOrders;
    use RefreshDatabase;

    /** The action lives in the order's payment-and-shipping section (not in the page's header), so it is reached with that section's context. */
    private function target(): TestAction
    {
        return TestAction::make('record_tracking')->schemaComponent(true, 'infolist');
    }

    private function actingAsAdministratorPanel(): StaffPanelUser
    {
        $roles = app(RoleRepository::class);
        $role = $roles->findSystemRoleByName('Administrator');

        if ($role === null) {
            app(StaffSystemRolesSeeder::class)->run($roles);
            $role = $roles->findSystemRoleByName('Administrator');
        }

        $staff = Staff::create('tracking.admin@example.com', app(PasswordHasher::class)->hash('password123'), 'Tracking Admin', $role);
        app(StaffRepository::class)->save($staff);
        $model = StaffPanelUser::find($staff->id());
        $this->actingAs($model, 'staff');
        session()->forget('password_hash_staff');

        return $model;
    }

    private function actingAsViewOnlyStaff(): StaffPanelUser
    {
        $role = Role::create('Order Viewer', [Permission::ORDER_VIEW]);
        app(RoleRepository::class)->save($role);
        $staff = Staff::create('tracking.viewer@example.com', app(PasswordHasher::class)->hash('password123'), 'Order Viewer', $role);
        app(StaffRepository::class)->save($staff);
        $model = StaffPanelUser::find($staff->id());
        $this->actingAs($model, 'staff');
        session()->forget('password_hash_staff');

        return $model;
    }

    private function orderIn(OrderStatus $status): string
    {
        return $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: $status)['orderId'];
    }

    private function number(string $orderId): ?string
    {
        $value = DB::table('orders')->where('id', $orderId)->value('tracking_number');

        return $value === null ? null : (string) $value;
    }

    private function trackingEvents(string $orderId): int
    {
        return DB::table('order_events')->where('order_id', $orderId)->where('type', 'tracking_recorded')->count();
    }

    /** Overrides BOX NOW's tracking page with a fake one (or one that answers null), so the tests do not depend on the real patterns. */
    private function bindTrackingPage(?string $pattern): void
    {
        $this->app->bind(CarrierRegistration::trackingKey('boxnow'), static fn (): TrackingLink => new class($pattern) implements TrackingLink {
            public function __construct(private readonly ?string $pattern) {}

            public function trackingUrl(string $number): ?string
            {
                return $this->pattern === null ? null : str_replace('{n}', rawurlencode($number), $this->pattern);
            }
        });
    }

    // ---- who sees the action, and when -----------------------------------------------------------------------------------------------------

    /** @return array<string, array{string, bool}> */
    public static function statuses(): array
    {
        return ['placed' => ['placed', true], 'confirmed' => ['confirmed', true], 'shipped' => ['shipped', true], 'delivered' => ['delivered', false], 'cancelled' => ['cancelled', false], 'refunded' => ['refunded', false]];
    }

    #[DataProvider('statuses')]
    public function test_the_action_is_offered_only_in_the_statuses_that_allow_a_set(string $status, bool $offered): void
    {
        $this->actingAsAdministratorPanel();
        $orderId = $this->orderIn(OrderStatus::from($status));

        $component = Livewire::test(ViewOrder::class, ['record' => $orderId]);

        $offered ? $component->assertActionVisible($this->target()) : $component->assertActionDoesNotExist($this->target());
    }

    public function test_the_action_is_hidden_without_order_manage(): void
    {
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);

        $this->actingAsViewOnlyStaff();

        Livewire::test(ViewOrder::class, ['record' => $orderId])->assertActionDoesNotExist($this->target());
    }

    // ---- saving ----------------------------------------------------------------------------------------------------------------------------------

    public function test_a_valid_number_is_saved_through_the_recorder_with_one_event_and_no_other_change(): void
    {
        $this->actingAsAdministratorPanel();
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);
        $hadShipmentTable = Schema::hasTable('shipments');

        Livewire::test(ViewOrder::class, ['record' => $orderId])
            ->callAction($this->target(), data: ['number' => 'ABC-1234'])
            ->assertHasNoActionErrors()
            ->assertNotified(__('orders.tracking.action.done'));

        $this->assertSame('ABC-1234', $this->number($orderId));
        $this->assertSame(1, $this->trackingEvents($orderId));
        $this->assertSame('confirmed', DB::table('orders')->where('id', $orderId)->value('status'), 'the order status is not touched');
        $this->assertSame($hadShipmentTable, Schema::hasTable('shipments'), 'no shipment table is created or dropped');
        $this->assertTrue(! Schema::hasTable('shipments') || DB::table('shipments')->count() === 0, 'and no shipment row exists');
    }

    /** @return array<string, array{string}> */
    public static function badNumbers(): array
    {
        return ['too short' => ['abc'], 'a space' => ['AB 1234'], 'cyrillic' => ['АБВГ1234'], 'an underscore' => ['AB_1234'], 'too long' => [str_repeat('A', 41)]];
    }

    #[DataProvider('badNumbers')]
    public function test_a_number_outside_the_pattern_is_refused_on_the_field_and_nothing_is_written(string $number): void
    {
        $this->actingAsAdministratorPanel();
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);

        Livewire::test(ViewOrder::class, ['record' => $orderId])
            ->callAction($this->target(), data: ['number' => $number])
            ->assertHasActionErrors(['number']);

        $this->assertNull($this->number($orderId));
        $this->assertSame(0, $this->trackingEvents($orderId));
    }

    public function test_an_empty_number_is_refused(): void
    {
        $this->actingAsAdministratorPanel();
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);

        Livewire::test(ViewOrder::class, ['record' => $orderId])
            ->callAction($this->target(), data: ['number' => ''])
            ->assertHasActionErrors(['number' => 'required']);

        $this->assertNull($this->number($orderId));
    }

    public function test_there_is_one_number_per_order_and_a_second_save_is_a_correction_with_a_new_event(): void
    {
        $this->actingAsAdministratorPanel();
        $orderId = $this->orderIn(OrderStatus::SHIPPED);

        $component = Livewire::test(ViewOrder::class, ['record' => $orderId]);
        $component->callAction($this->target(), data: ['number' => 'ABC-1234'])->assertHasNoActionErrors();
        $component->callAction($this->target(), data: ['number' => 'XYZ-9999'])->assertHasNoActionErrors();

        $this->assertSame('XYZ-9999', $this->number($orderId), 'the column holds one, the current number');
        $this->assertSame(2, $this->trackingEvents($orderId), 'the history keeps both');
        $this->assertSame(1, DB::table('orders')->where('id', $orderId)->whereNotNull('tracking_number')->count());
    }

    public function test_saving_the_same_number_again_writes_nothing_and_says_so(): void
    {
        $this->actingAsAdministratorPanel();
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);
        app(OrderTrackingRecorder::class)->record($orderId, 'ABC-1234', OrderTrackingRecorder::SOURCE_MANUAL, new DateTimeImmutable);

        Livewire::test(ViewOrder::class, ['record' => $orderId])
            ->callAction($this->target(), data: ['number' => 'ABC-1234'])
            ->assertNotified(__('orders.tracking.action.unchanged'));

        $this->assertSame(1, $this->trackingEvents($orderId));
    }

    public function test_a_status_that_closed_after_the_page_was_opened_is_refused_with_a_notice_and_nothing_is_written(): void
    {
        $this->actingAsAdministratorPanel();
        $orderId = $this->orderIn(OrderStatus::CONFIRMED);

        $component = Livewire::test(ViewOrder::class, ['record' => $orderId]);
        DB::table('orders')->where('id', $orderId)->update(['status' => 'delivered']);
        $component->callAction($this->target(), data: ['number' => 'ABC-1234']);

        $this->assertNull($this->number($orderId));
        $this->assertSame(0, $this->trackingEvents($orderId));
    }

    // ---- the link ------------------------------------------------------------------------------------------------------------------------------------

    public function test_the_number_is_a_link_when_the_courier_has_a_tracking_page_escaped_and_opened_safely(): void
    {
        $this->actingAsAdministratorPanel();
        $orderId = $this->orderIn(OrderStatus::SHIPPED);
        DB::table('orders')->where('id', $orderId)->update(['carrier_code' => 'boxnow', 'tracking_number' => 'ABC-1234']);
        $this->bindTrackingPage('https://track.example.test/t?n={n}&lang=bg');

        $html = Livewire::test(ViewOrder::class, ['record' => $orderId])->html();

        $this->assertSame(1, preg_match('#<a\b[^>]*href="https://track\.example\.test/t\?n=ABC-1234&amp;lang=bg"[^>]*>#', $html, $m), 'a link with the escaped address');
        $this->assertStringContainsString('target="_blank"', $m[0]);
        $this->assertStringContainsString('rel="noopener noreferrer"', $m[0]);
        $this->assertStringNotContainsString('&lang=bg"', $html, 'the ampersand is escaped');
    }

    public function test_the_number_is_plain_text_when_the_courier_has_no_page(): void
    {
        $this->actingAsAdministratorPanel();
        $orderId = $this->orderIn(OrderStatus::SHIPPED);
        DB::table('orders')->where('id', $orderId)->update(['carrier_code' => 'boxnow', 'tracking_number' => 'ABC-1234']);
        $this->bindTrackingPage(null); // no real courier lacks a page any more: one courier's binding is overridden with a page that answers null

        $html = Livewire::test(ViewOrder::class, ['record' => $orderId])->html();

        $this->assertStringContainsString('ABC-1234', $html);
        $this->assertSame(0, preg_match('#<a\b[^>]*>\s*ABC-1234#', $html), 'not a link: the page answered null');
    }

    public function test_an_http_address_or_a_script_address_is_never_printed_as_a_link(): void
    {
        $this->actingAsAdministratorPanel();
        $orderId = $this->orderIn(OrderStatus::SHIPPED);
        DB::table('orders')->where('id', $orderId)->update(['carrier_code' => 'boxnow', 'tracking_number' => 'ABC-1234']);

        foreach (['http://track.example.test/{n}', 'javascript:alert({n})', '//track.example.test/{n}', 'https://x.example.test/{n}"onmouseover="x'] as $pattern) {
            $this->bindTrackingPage($pattern);

            $html = Livewire::test(ViewOrder::class, ['record' => $orderId])->html();

            $this->assertStringNotContainsString('track.example.test', $html, $pattern);
            $this->assertStringNotContainsString('javascript:', $html, $pattern);
            $this->assertStringNotContainsString('onmouseover', $html, $pattern);
        }
    }
}
