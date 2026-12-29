<?php

namespace Tests\Feature\Shipments;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\StaffPanelUser;
use App\Settings\Contracts\SiteSettingsRepository;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\CreatedParcel;
use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipments\ShipmentParcelSpec;
use EasyCo\Shipments\ShipmentSpec;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\LabelDocument;
use EasyCo\Shipping\Carrier\ShipmentError;
use EasyCo\Shipping\Carrier\ShipmentOutcome;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Role;
use EasyCo\Staff\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\TestCase;

/** COUR-3a.7: GET admin/orders/{order}/voucher-label, the label shown inline in a new tab. FakeVoucherGateway, no network. */
class VoucherLabelRouteTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use RefreshDatabase;

    private FakeVoucherGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableBoxNow();
        $this->gateway = new FakeVoucherGateway;
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), $this->gateway);
        app(SiteSettingsRepository::class)->set('couriers.boxnow.waybills', 'one_click');
    }

    private function order(): string
    {
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: OrderStatus::CONFIRMED, settle: false)['orderId'];
        DB::table('orders')->where('id', $orderId)->update(['carrier_code' => 'boxnow']);

        return $orderId;
    }

    private function shipment(string $orderId, string $state = 'created', string $number = '1234567890'): void
    {
        $spec = new ShipmentSpec(
            destinationKind: DestinationKind::LOCKER, currency: 'EUR', parcels: [new ShipmentParcelSpec(1000, 2)], destinationRef: '5365', originRef: '2',
            serviceCode: 'locker', requestSnapshot: ['courier' => 'boxnow', 'order_number_prefix' => '', 'order_number' => $orderId.'-1'],
        );
        $shipment = Shipment::request($orderId, 1, 'boxnow', $spec, 7, new DateTimeImmutable);
        $repo = app(ShipmentRepository::class);
        $repo->save($shipment);
        $now = new DateTimeImmutable;

        if ($state !== 'requesting') {
            match ($state) {
                'failed' => $shipment->markFailed('phone_invalid', $now),
                'unknown' => $shipment->markUnknown('unknown_outcome', $now),
                default => $shipment->markCreated('REQ-'.$orderId, $number, [new CreatedParcel(1, $number, $number)], $now),
            };
        }

        if (in_array($state, ['cancel_requested', 'cancelled'], true)) {
            $shipment->requestCancel($now, 7);
        }

        if ($state === 'cancelled') {
            $shipment->markCancelled($now, 7);
        }

        $repo->save($shipment);
    }

    private function url(string $orderId): string
    {
        return route('filament.admin.orders.voucher-label', ['order' => $orderId]);
    }

    /** @param list<Permission> $permissions */
    private function actingWith(array $permissions): void
    {
        $role = Role::create('Custom '.Str::uuid(), $permissions);
        app(RoleRepository::class)->save($role);
        $staff = Staff::create('custom-'.Str::uuid().'@example.com', app(PasswordHasher::class)->hash('password123'), 'Custom Tester', $role);
        app(StaffRepository::class)->save($staff);
        $this->actingAs(StaffPanelUser::find($staff->id()), 'staff');
        session()->forget('password_hash_staff');
    }

    private function pdf(string $bytes): ShipmentOutcome
    {
        return ShipmentOutcome::ok(200, null, [], new LabelDocument($bytes));
    }

    private function snapshot(string $orderId): array
    {
        return [
            (array) DB::table('orders')->where('id', $orderId)->first(),
            DB::table('shipments')->where('order_id', $orderId)->get()->map(fn ($r) => (array) $r)->all(),
            DB::table('shipment_events')->count(), DB::table('order_events')->count(),
        ];
    }

    public function test_a_guest_is_sent_to_the_login_and_nothing_is_asked_of_the_courier(): void
    {
        $orderId = $this->order();
        $this->shipment($orderId);

        $this->get($this->url($orderId))->assertRedirect(route('filament.admin.auth.login'));
        $this->assertSame([], $this->gateway->labels);
    }

    public function test_without_order_manage_it_is_forbidden_and_with_it_alone_it_is_served(): void
    {
        $orderId = $this->order();
        $this->shipment($orderId);

        $this->actingWith([Permission::ORDER_VIEW]);
        $this->get($this->url($orderId))->assertForbidden();
        $this->assertSame([], $this->gateway->labels);

        $this->actingWith([Permission::ORDER_MANAGE]);
        $this->gateway->answerLabel(FakeVoucherGateway::pdf());
        $this->get($this->url($orderId))->assertOk();
    }

    public function test_the_headers_show_it_inline_with_a_safe_name_and_nothing_changes_in_our_data(): void
    {
        $this->actAsPanelAdministrator();
        $orderId = $this->order();
        $this->shipment($orderId, 'created', '1234567890');
        // SEC-5d: a number like this can no longer be stored through the aggregate; a row that already holds one (written before the rule) must still print with a safe name
        DB::table('shipments')->where('order_id', $orderId)->update(['tracking_number' => 'AB 12"/..;\\x-9_z']);
        $this->gateway->answerLabel($this->pdf("%PDF-1.4\nbody"));
        $before = $this->snapshot($orderId);

        $response = $this->get($this->url($orderId))->assertOk();

        $this->assertSame("%PDF-1.4\nbody", $response->getContent());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('inline; filename="AB12x-9z.pdf"', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame($before, $this->snapshot($orderId));
    }

    /** @return array<string, array{0: ?string}> */
    public static function notPrintable(): array
    {
        return ['no voucher' => [null], 'requesting' => ['requesting'], 'unknown' => ['unknown'], 'failed' => ['failed'], 'cancel requested' => ['cancel_requested'], 'cancelled' => ['cancelled']];
    }

    #[DataProvider('notPrintable')]
    public function test_a_voucher_that_is_not_created_is_refused_without_asking_the_courier(?string $state): void
    {
        $this->actAsPanelAdministrator();
        $orderId = $this->order();

        if ($state !== null) {
            $this->shipment($orderId, $state);
        }

        $this->get($this->url($orderId))->assertStatus(409)->assertSee(\App\Shipments\VoucherMessages::text('shipments.reason.not_created', 'boxnow'));
        $this->assertSame([], $this->gateway->labels);
    }

    public function test_another_orders_voucher_cannot_be_reached_and_a_missing_order_is_not_a_500(): void
    {
        $this->actAsPanelAdministrator();
        $mine = $this->order();
        $other = $this->order();
        $this->shipment($other);

        $this->get($this->url($mine))->assertStatus(409);
        $this->get($this->url('999999'))->assertNotFound();
        $this->get($this->url('abc'))->assertNotFound();
        $this->assertSame([], $this->gateway->labels);
    }

    /** COUR-4c: the mode decides only about new waybills; an existing one still prints. */
    public function test_a_courier_that_is_not_one_click_any_more_still_prints_an_existing_waybill(): void
    {
        $this->actAsPanelAdministrator();
        $orderId = $this->order();
        $this->shipment($orderId);
        app(SiteSettingsRepository::class)->set('couriers.boxnow.waybills', 'manual');
        $this->gateway->answerLabel(FakeVoucherGateway::pdf());

        $this->get($this->url($orderId))->assertOk();
    }

    public function test_bytes_that_are_not_a_pdf_or_are_too_big_give_the_friendly_page(): void
    {
        $this->actAsPanelAdministrator();
        $orderId = $this->order();
        $this->shipment($orderId);

        foreach (['<html>courier error SECRET</html>', "%PDF-1.4\n".str_repeat('a', 5 * 1024 * 1024)] as $bytes) {
            $this->gateway->answerLabel($this->pdf($bytes));
            $response = $this->get($this->url($orderId))->assertStatus(502);
            $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
            $response->assertSee(\App\Shipments\VoucherMessages::text('shipments.notify.label_unavailable', 'boxnow', ['reason' => \App\Shipments\VoucherMessages::text('shipments.reason.label_unavailable', 'boxnow')]));
            $response->assertDontSee('SECRET');
        }
    }

    public function test_an_unavailable_label_and_a_courier_error_have_their_own_status(): void
    {
        $this->actAsPanelAdministrator();
        $orderId = $this->order();
        $this->shipment($orderId);

        $this->gateway->answerLabel(ShipmentOutcome::failed(ShipmentError::LABEL_UNAVAILABLE));
        $this->get($this->url($orderId))->assertStatus(409);

        $this->gateway->answerLabel(ShipmentOutcome::failed(ShipmentError::AUTH_FAILED));
        $this->get($this->url($orderId))->assertStatus(502)->assertSee(\App\Shipments\VoucherMessages::text('shipments.reason.auth_failed', 'boxnow'));
    }

    public function test_the_page_is_in_the_stores_language(): void
    {
        $this->actAsPanelAdministrator();
        $orderId = $this->order();

        foreach (['bg', 'en'] as $locale) {
            app(SiteSettingsRepository::class)->set('storefront.locale', $locale);
            app()->setLocale($locale);
            $response = $this->get($this->url($orderId))->assertStatus(409);
            $this->assertStringContainsString('<html lang="'.app()->getLocale().'">', $response->getContent());
        }
    }

    /** CHK-PP-3: the friendly page stays, and the failure is logged by its class alone (a message may carry the recipient's data) */
    public function test_a_thrown_exception_gives_the_friendly_page_and_is_logged_by_class_only(): void
    {
        $this->actAsPanelAdministrator();
        $orderId = $this->order();
        $this->mock(ShipmentRepository::class)->shouldReceive('findLiveByOrderId')->andThrow(new \RuntimeException('SECRET +359888111222'));
        \Illuminate\Support\Facades\Log::spy();

        $this->get($this->url($orderId))->assertStatus(502)->assertDontSee('SECRET');

        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')
            ->withArgs(fn (string $message, array $context = []): bool => $message === 'Voucher label failed.' && $context === ['exception' => \RuntimeException::class])
            ->once();
    }

    public function test_it_is_throttled_per_member_of_staff(): void
    {
        $this->actAsPanelAdministrator();
        $orderId = $this->order();
        config()->set('security.voucher_label_per_minute', 3);

        for ($i = 0; $i < 3; $i++) {
            $this->get($this->url($orderId))->assertStatus(409);
        }

        $this->get($this->url($orderId))->assertStatus(429);
    }

    public function test_the_block_renders_a_new_tab_link_to_the_route_and_no_wire_download(): void
    {
        $this->actAsPanelAdministrator();
        $orderId = $this->order();
        $this->shipment($orderId);

        $html = Livewire::test(ViewOrder::class, ['record' => $orderId])->html();

        $this->assertSame(1, preg_match('/<a\b[^>]*data-voucher-label[^>]*>/s', $html, $m));
        $this->assertStringContainsString('href="'.e($this->url($orderId)).'"', $m[0]);
        $this->assertStringContainsString('target="_blank"', $m[0]);
        $this->assertStringContainsString('rel="noopener noreferrer"', $m[0]);
        $this->assertStringNotContainsString('wire:click', $m[0]);
        $this->assertStringNotContainsString('downloadVoucherLabel', $html);
    }
}
