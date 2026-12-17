<?php

namespace Tests\Feature\Shipments;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\StaffPanelUser;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\ShipmentService;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Enums\ShipmentState;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipments\ShipmentParcelSpec;
use EasyCo\Shipments\ShipmentSpec;
use EasyCo\Shipping\Carrier\CarrierRegistration;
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
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\TestCase;

/**
 * COUR-3a.5: the block «Товарителница / ваучер» on the admin order page, against the FAKE voucher gateway (no network). The states come from the aggregate,
 * every refusal is a translated sentence, the order status is never changed by the block, and every action is re-authorised on the server.
 */
class OrderVoucherBlockTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    private FakeVoucherGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableBoxNow();
        $this->gateway = new FakeVoucherGateway;
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), $this->gateway);

        $settings = app(SiteSettingsRepository::class);
        $settings->set('couriers.boxnow.waybills', 'one_click');
        $this->fillSender();

        $this->actAsPanelAdministrator();
    }

    private function fillSender(): void
    {
        $settings = app(SiteSettingsRepository::class);
        $settings->set('couriers.boxnow.test.origin_id', '2');
        $settings->set('couriers.boxnow.sender_name', 'Shop Test Ltd');
        $settings->set('couriers.boxnow.sender_phone', '+35921234567');
        $settings->set('couriers.boxnow.sender_email', 'shop@example.test');
    }

    /** @param array{status?: OrderStatus, method?: string|null, cod?: int, carrier?: string, phone?: string} $o */
    private function order(array $o = []): string
    {
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: $o['status'] ?? OrderStatus::CONFIRMED, settle: false)['orderId'];

        $this->deliverToPickupPoint($orderId);
        DB::table('order_pickup_points')->insert([
            'order_id' => $orderId, 'point_id' => null, 'carrier_code' => 'boxnow', 'external_ref' => '5365', 'kind' => 'locker',
            'name' => 'Test Locker 1', 'address_line' => 'Test street 1', 'settlement_name' => 'Sofia', 'postcode' => '1000', 'created_at' => now(),
        ]);
        DB::table('orders')->where('id', $orderId)->update(['carrier_code' => $o['carrier'] ?? 'boxnow'] + (isset($o['phone']) ? ['phone' => $o['phone']] : []));

        $method = array_key_exists('method', $o) ? $o['method'] : 'cash_on_delivery';

        if ($method !== null) {
            $this->payment($orderId, $method, $o['cod'] ?? 2550);
        }

        return $orderId;
    }

    private function payment(string $orderId, string $method, int $amount): void
    {
        $payment = Payment::create($orderId, $method, Money::fromMinorUnits($amount, 'EUR'), PaymentStatus::PENDING);
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));
        app(PaymentRepository::class)->save($payment);
    }

    private function page(string $orderId): Testable
    {
        return Livewire::test(ViewOrder::class, ['record' => $orderId]);
    }

    private function row(string $orderId): ?object
    {
        return DB::table('shipments')->where('order_id', $orderId)->orderByDesc('attempt')->first();
    }

    private function statusOf(string $orderId): string
    {
        return (string) DB::table('orders')->where('id', $orderId)->value('status');
    }

    /** The block's own markup only (the rest of the page holds the recipient's data by design). */
    private function block(Testable $page): string
    {
        $html = $page->html();
        $at = strpos($html, 'data-voucher-block');

        return $at === false ? '' : substr($html, $at);
    }

    private function createButtonTag(Testable $page): ?string
    {
        return preg_match('/<button[^>]*data-voucher-create[^>]*>/s', $page->html(), $m) === 1 ? $m[0] : null;
    }

    private function labelUrl(string $orderId): string
    {
        return route('filament.admin.orders.voucher-label', ['order' => $orderId]);
    }

    private function created(string $orderId): void
    {
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->page($orderId)->set('voucherSize', '2')->call('createVoucher');
    }

    private function staffWithOnly(array $permissions): void
    {
        $role = Role::create('Custom '.Str::uuid(), $permissions);
        app(RoleRepository::class)->save($role);
        $staff = Staff::create('custom-'.Str::uuid().'@example.com', app(PasswordHasher::class)->hash('password123'), 'Custom Tester', $role);
        app(StaffRepository::class)->save($staff);
        $this->actingAs(StaffPanelUser::find($staff->id()), 'staff');
        session()->forget('password_hash_staff');
    }

    // ---- 1, 2: no shipment yet ---------------------------------------------------------------------------------------------------------------

    public function test_a_confirmed_order_shows_the_form_with_no_size_chosen_and_the_create_button_disabled(): void
    {
        $orderId = $this->order();
        $page = $this->page($orderId);
        $block = $this->block($page);

        $this->assertStringContainsString('data-voucher-state="none"', $block);
        $this->assertStringContainsString('data-voucher-form', $block);

        foreach (['1', '2', '3'] as $code) {
            $this->assertStringContainsString('data-voucher-size-option="'.$code.'"', $block);
        }

        $this->assertStringNotContainsString('checked', preg_replace('/x-model/', '', $block) ?? '', 'no size is preselected');
        $this->assertMatchesRegularExpression('/\sdisabled(=|\s|>)/', (string) $this->createButtonTag($page), 'disabled until a size is chosen');
        $this->assertStringContainsString(e(__('shipments.block.sms')), $block);
        $this->assertStringContainsString('888 123 456', preg_replace('/\s+/u', ' ', $block) ?? '', 'the phone the voucher will use');
        $this->assertStringContainsString('data-voucher-collect="cod"', $block);
        $this->assertStringContainsString('25.50 EUR', $block, 'the amount the customer sees in the payment link');
        $this->assertStringNotContainsString('payment_mode', $block, 'no payment-method choice anywhere');
    }

    public function test_a_prepaid_order_says_there_is_nothing_to_pay(): void
    {
        $orderId = $this->order(['method' => null]);

        $this->assertStringContainsString('data-voucher-collect="prepaid"', $this->block($this->page($orderId)));
    }

    public function test_a_shipped_order_keeps_the_block_but_has_no_form_and_says_why(): void
    {
        $orderId = $this->order(['status' => OrderStatus::SHIPPED]);
        $block = $this->block($this->page($orderId));

        $this->assertStringContainsString('data-voucher-why="status_shipped"', $block);
        $this->assertStringContainsString(e(__('shipments.block.why.status_shipped')), $block);
        $this->assertStringNotContainsString('data-voucher-form', $block);
        $this->assertStringNotContainsString('data-voucher-create', $block);
    }

    public function test_a_placed_order_has_no_form_and_the_other_status_line(): void
    {
        $orderId = $this->order(['status' => OrderStatus::PLACED]);
        $block = $this->block($this->page($orderId));

        $this->assertStringContainsString('data-voucher-why="status_other"', $block);
        $this->assertStringNotContainsString('data-voucher-form', $block);
    }

    /** @return array<string, array{0: OrderStatus}> */
    public static function ordersThatMayNotShip(): array
    {
        return ['cancelled' => [OrderStatus::CANCELLED], 'refunded' => [OrderStatus::REFUNDED], 'delivered' => [OrderStatus::DELIVERED]];
    }

    /** VAL-2a: the block says why and draws no form and no button; and a direct call of the action is refused (a neutral notice), writes nothing and never reaches the courier. */
    #[\PHPUnit\Framework\Attributes\DataProvider('ordersThatMayNotShip')]
    public function test_an_order_that_may_not_ship_has_no_create_button_and_a_direct_call_is_refused(OrderStatus $status): void
    {
        $orderId = $this->order(['status' => $status]);
        $page = $this->page($orderId);
        $block = $this->block($page);

        $this->assertStringContainsString('data-voucher-why="status_other"', $block);
        $this->assertStringNotContainsString('data-voucher-form', $block);
        $this->assertStringNotContainsString('data-voucher-create', $block);
        $this->assertStringNotContainsString('Създай ваучер', $block);
        $this->assertNull($this->createButtonTag($page));

        $page->set('voucherSize', '2')->call('createVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.reason.order_not_confirmed', 'boxnow'));

        $this->assertNull($this->row($orderId), 'no attempt row');
        $this->assertSame([], $this->gateway->creates, 'the courier is not called');
        $this->assertSame($status->value, $this->statusOf($orderId), 'the status is not moved');

        foreach (['bg' => 'Потвърд', 'en' => 'Confirm the order'] as $locale => $advice) {
            $this->assertStringNotContainsString($advice, __('shipments.reason.order_not_confirmed', [], $locale), $locale.': the notice does not tell staff to confirm an order that cannot be confirmed');
        }
    }

    /** VAL-2a.1: an unpaid bank transfer gets no form either (the service's own payment rule), says why, runs no panel view; a direct call is refused and writes nothing. */
    public function test_an_unpaid_bank_transfer_has_no_form_no_button_no_panel_and_a_direct_call_is_refused(): void
    {
        $orderId = $this->order(['method' => 'bank_transfer']);
        $page = $this->page($orderId);
        $block = $this->block($page);

        $this->assertStringContainsString('data-voucher-why="bank_transfer_unpaid"', $block);
        $this->assertStringContainsString(e(__('shipments.block.why.bank_transfer_unpaid')), $block);
        $this->assertStringNotContainsString('data-voucher-form', $block);
        $this->assertStringNotContainsString('data-voucher-create', $block);
        $this->assertStringNotContainsString('data-voucher-panel', $block);
        $this->assertNull($this->createButtonTag($page));

        $page->set('voucherSize', '2')->call('createVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.reason.bank_transfer_unpaid', 'boxnow'));

        $this->assertNull($this->row($orderId), 'no attempt row');
        $this->assertSame([], $this->gateway->creates, 'the courier is not called');
        $this->assertSame('confirmed', $this->statusOf($orderId));
    }

    public function test_a_paid_bank_transfer_shows_the_form(): void
    {
        $orderId = $this->order(['method' => null]);
        $payment = Payment::create($orderId, 'bank_transfer', Money::fromMinorUnits(2550, 'EUR'), PaymentStatus::PENDING);
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));
        $payment->confirm(new DateTimeImmutable('2026-09-28 09:30:00'));
        app(PaymentRepository::class)->save($payment);

        $block = $this->block($this->page($orderId));

        $this->assertStringContainsString('data-voucher-form', $block);
        $this->assertStringContainsString('data-voucher-create', $block);
        $this->assertStringNotContainsString('data-voucher-why', $block);
    }

    public function test_the_page_and_the_service_share_one_status_rule(): void
    {
        foreach (OrderStatus::cases() as $status) {
            $this->assertSame($status === OrderStatus::CONFIRMED, ShipmentService::statusAllowsVoucher($status), $status->value);
        }

        $this->assertFalse(ShipmentService::statusAllowsVoucher(null));
    }

    public function test_missing_sender_data_replaces_the_form_with_the_sender_message(): void
    {
        app(SiteSettingsRepository::class)->forget('couriers.boxnow.test.origin_id');
        $orderId = $this->order();
        $block = $this->block($this->page($orderId));

        $this->assertStringContainsString('data-voucher-why="sender_missing"', $block);
        $this->assertStringContainsString(e(\App\Shipments\VoucherMessages::text('shipments.block.sender_missing', 'boxnow')), $block);
        $this->assertStringNotContainsString('data-voucher-form', $block);
    }

    public function test_the_block_is_not_shown_for_a_manual_courier_or_a_manual_setting(): void
    {
        $orderId = $this->order(['carrier' => 'econt']);
        $this->assertStringNotContainsString('data-voucher-block', $this->page($orderId)->html(), 'an Econt order');

        $other = $this->order();
        app(SiteSettingsRepository::class)->set('couriers.boxnow.waybills', 'manual');
        $this->assertStringNotContainsString('data-voucher-block', $this->page($other)->html(), 'BOX NOW set to manual');
    }

    // ---- create -------------------------------------------------------------------------------------------------------------------------------

    public function test_create_without_a_size_is_refused_and_nothing_is_created(): void
    {
        $orderId = $this->order();

        $this->page($orderId)->call('createVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.reason.size_missing', 'boxnow'));
        $this->page($orderId)->set('voucherSize', '9')->call('createVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.reason.size_missing', 'boxnow'));

        $this->assertNull($this->row($orderId));
        $this->assertSame([], $this->gateway->creates);
    }

    public function test_a_chosen_size_creates_the_voucher_sets_the_tracking_number_and_never_touches_the_status(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created(['1234567890']));

        $page = $this->page($orderId)->set('voucherSize', '3')->call('createVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.notify.created', 'boxnow'));

        $this->assertSame('created', $this->row($orderId)->state);
        $this->assertSame('1234567890', DB::table('orders')->where('id', $orderId)->value('tracking_number'));
        $this->assertSame('confirmed', $this->statusOf($orderId), 'the block never changes the order status');
        $this->assertSame('3', $this->gateway->creates[0]->parcels[0]->sizeCode);
        $this->assertSame('2', $this->gateway->creates[0]->originRef, 'the warehouse the merchant typed');
        $this->assertSame('Shop Test Ltd', $this->gateway->creates[0]->originContactName);

        $block = $this->block($page);
        $this->assertStringContainsString('data-voucher-state="created"', $block);
        $this->assertStringContainsString('1234567890', $block);
        $this->assertStringContainsString('data-voucher-label', $block);
        $this->assertStringNotContainsString('data-voucher-form', $block);
    }

    public function test_the_status_hint_says_shipped_is_set_by_hand(): void
    {
        $block = $this->block($this->page($this->order()));

        $this->assertStringContainsString(e(__('shipments.block.status_hint')), $block);
    }

    public function test_a_second_click_does_not_create_a_second_live_voucher(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created())->answerCreate(FakeVoucherGateway::created(['9999999999']));

        // two clicks that both carry the chosen size (the second request is sent before the first answer arrives)
        $page = $this->page($orderId)->set('voucherSize', '2')->call('createVoucher')->set('voucherSize', '2')->call('createVoucher');

        $this->assertSame(1, DB::table('shipments')->where('order_id', $orderId)->count());
        $this->assertCount(1, $this->gateway->creates, 'the courier was asked once');
        $page->assertNotified(\App\Shipments\VoucherMessages::text('shipments.reason.already_live', 'boxnow'));
    }

    /** @return array<string, array{string, string}> */
    public static function failures(): array
    {
        return [
            'phone' => [ShipmentError::PHONE_INVALID, 'phone_invalid'],
            'cod not allowed' => [ShipmentError::COD_NOT_ALLOWED, 'cod_not_allowed'],
            'overdue' => [ShipmentError::ACCOUNT_OVERDUE, 'account_overdue'],
            'courier down' => [ShipmentError::COURIER_UNAVAILABLE, 'courier_unavailable'],
            'rejected' => [ShipmentError::REJECTED, 'rejected'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function test_a_failed_create_shows_the_reason_in_plain_words_and_offers_a_new_attempt(string $code, string $key): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(ShipmentOutcome::failed($code));

        $page = $this->page($orderId)->set('voucherSize', '1')->call('createVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.notify.failed', 'boxnow', ['reason' => \App\Shipments\VoucherMessages::text('shipments.reason.'.$key, 'boxnow')]));
        $block = $this->block($page);

        $this->assertSame('failed', $this->row($orderId)->state);
        $this->assertStringContainsString('data-voucher-state="failed"', $block);
        $this->assertStringContainsString(e(\App\Shipments\VoucherMessages::text('shipments.reason.'.$key, 'boxnow')), $block);
        $this->assertStringContainsString('data-voucher-form', $block, 'a new attempt is offered');

        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->page($orderId)->set('voucherSize', '1')->call('createVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.notify.created', 'boxnow'));
        $this->assertSame('created', $this->row($orderId)->state);
        $this->assertSame(2, (int) $this->row($orderId)->attempt);
    }

    public function test_the_refusals_of_the_service_are_shown_as_their_own_sentences(): void
    {
        // an invalid phone
        $bad = $this->order(['phone' => '123']);
        $page = $this->page($bad);
        $this->assertStringContainsString('data-voucher-phone-warning', $this->block($page));
        $page->set('voucherSize', '2')->call('createVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.reason.phone_invalid', 'boxnow'));
        $this->assertNull($this->row($bad));

        // an unclear cash on delivery: two pending payments
        $unclear = $this->order();
        $this->payment($unclear, 'cash_on_delivery', 1000);
        $page = $this->page($unclear);
        $this->assertStringContainsString('data-voucher-collect="unclear"', $this->block($page));
        $page->set('voucherSize', '2')->call('createVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.reason.cod_state_unclear', 'boxnow'));

        // a bank transfer that is not paid
        $transfer = $this->order(['method' => 'bank_transfer']);
        $this->page($transfer)->set('voucherSize', '2')->call('createVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.reason.bank_transfer_unpaid', 'boxnow'));

        $this->assertSame([], $this->gateway->creates, 'none of them reached the courier');
        $this->assertSame(0, DB::table('shipments')->count());
    }

    // ---- 3, 6: requesting and unknown ---------------------------------------------------------------------------------------------------------

    private function requestingShipment(string $orderId, int $ageSeconds = 0): Shipment
    {
        $spec = new ShipmentSpec(
            destinationKind: DestinationKind::LOCKER,
            currency: 'EUR',
            parcels: [new ShipmentParcelSpec(1000, 2)],
            destinationRef: '5365',
            originRef: '2',
            serviceCode: 'locker',
            requestSnapshot: ['courier' => 'boxnow', 'order_number_prefix' => '', 'order_number' => $orderId.'-1'],
        );
        $shipment = Shipment::request($orderId, 1, 'boxnow', $spec, 7, new DateTimeImmutable);
        app(ShipmentRepository::class)->save($shipment);

        if ($ageSeconds > 0) {
            DB::table('shipments')->where('id', $shipment->id())->update(['created_at' => now()->subSeconds($ageSeconds), 'updated_at' => now()->subSeconds($ageSeconds)]);
        }

        return $shipment;
    }

    public function test_a_young_requesting_shipment_says_it_is_processing_and_offers_no_check(): void
    {
        $orderId = $this->order();
        $this->requestingShipment($orderId);
        $page = $this->page($orderId);
        $block = $this->block($page);

        $this->assertStringContainsString('data-voucher-state="requesting"', $block);
        $this->assertStringContainsString(e(__('shipments.block.requesting')), $block);
        $this->assertStringNotContainsString('data-voucher-form', $block);
        $this->assertStringNotContainsString('resolveVoucher', $block);

        // the action called anyway is a friendly «still requesting», not an error and not a lookup
        $page->callAction('resolveVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.reason.still_requesting', 'boxnow'));
        $this->assertSame([], $this->gateway->finds);
        $this->assertSame('requesting', $this->row($orderId)->state);
    }

    public function test_an_old_requesting_shipment_offers_the_check_and_it_recovers_it(): void
    {
        $orderId = $this->order();
        $this->requestingShipment($orderId, ShipmentService::REQUESTING_STALE_AFTER_SECONDS + 60);
        $page = $this->page($orderId);

        $this->assertStringContainsString('data-voucher-state="requesting_stale"', $this->block($page));
        $this->assertStringContainsString('resolveVoucher', $this->block($page));

        $this->gateway->answerFind(ShipmentOutcome::ok(200, null, ['5551234567']));
        $page->callAction('resolveVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.notify.created', 'boxnow'));

        $this->assertSame('created', $this->row($orderId)->state);
        $this->assertSame('5551234567', DB::table('orders')->where('id', $orderId)->value('tracking_number'));
    }

    public function test_an_unknown_voucher_explains_itself_offers_the_check_and_no_form(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(ShipmentOutcome::unknown('timeout'));
        $page = $this->page($orderId)->set('voucherSize', '2')->call('createVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.notify.unknown', 'boxnow'));
        $block = $this->block($page);

        $this->assertSame('unknown', $this->row($orderId)->state);
        $this->assertStringContainsString('data-voucher-state="unknown"', $block);
        $this->assertStringContainsString(e(\App\Shipments\VoucherMessages::text('shipments.block.unknown_title', 'boxnow')), $block);
        $this->assertStringContainsString('resolveVoucher', $block);
        $this->assertStringNotContainsString('data-voucher-form', $block, 'no second voucher while this one is unclear');

        // nothing found: it stays unknown
        $this->gateway->answerFind(ShipmentOutcome::ok(200, null, []));
        $page->callAction('resolveVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.notify.still_unknown', 'boxnow'));
        $this->assertSame('unknown', $this->row($orderId)->state);

        // found
        $this->gateway->answerFind(ShipmentOutcome::ok(200, null, ['7777777777']));
        $page->callAction('resolveVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.notify.created', 'boxnow'));
        $this->assertSame('created', $this->row($orderId)->state);
    }

    // ---- 4, 7, 8: created, cancel, cancelled -------------------------------------------------------------------------------------------------

    public function test_the_label_is_served_as_a_pdf_and_nothing_is_stored(): void
    {
        $orderId = $this->order();
        $this->created($orderId);
        $before = DB::table('shipment_events')->count();
        $this->gateway->answerLabel(FakeVoucherGateway::pdf());

        $response = $this->get($this->labelUrl($orderId))->assertOk();

        $this->assertSame("%PDF-1.4\nfake", $response->getContent());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertNull($this->row($orderId)->label_path);
        $this->assertSame($before, DB::table('shipment_events')->count(), 'no «label stored» row: the bytes are never kept');
    }

    public function test_a_label_that_is_not_ready_is_a_sentence_not_an_error(): void
    {
        $orderId = $this->order();
        $this->created($orderId);
        $this->gateway->answerLabel(ShipmentOutcome::failed(ShipmentError::LABEL_UNAVAILABLE));

        $this->get($this->labelUrl($orderId))->assertStatus(409)
            ->assertSee(\App\Shipments\VoucherMessages::text('shipments.notify.label_unavailable', 'boxnow', ['reason' => \App\Shipments\VoucherMessages::text('shipments.reason.label_unavailable', 'boxnow')]));
    }

    public function test_cancelling_asks_first_cancels_and_offers_a_new_attempt_for_a_confirmed_order(): void
    {
        $orderId = $this->order();
        $this->created($orderId);
        $page = $this->page($orderId);

        $this->assertStringContainsString('cancelVoucher', $this->block($page));
        $this->gateway->answerCancel(ShipmentOutcome::ok(200));
        $page->mountAction('cancelVoucher')->assertActionMounted('cancelVoucher');
        $this->assertSame([], $this->gateway->cancels, 'the modal asks first: nothing was sent');

        $page->callMountedAction()->assertNotified(\App\Shipments\VoucherMessages::text('shipments.notify.cancelled', 'boxnow'));

        $this->assertSame('cancelled', $this->row($orderId)->state);
        $this->assertSame('confirmed', $this->statusOf($orderId));
        $block = $this->block($this->page($orderId));
        $this->assertStringContainsString('data-voucher-state="cancelled"', $block);
        $this->assertStringContainsString('data-voucher-form', $block, 'a new attempt is possible');
    }

    public function test_a_cancel_the_courier_refuses_changes_nothing_and_a_lost_answer_is_cancel_requested(): void
    {
        $orderId = $this->order();
        $this->created($orderId);
        $page = $this->page($orderId);

        $this->gateway->answerCancel(ShipmentOutcome::failed(ShipmentError::CANNOT_CANCEL));
        $page->callAction('cancelVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.notify.cancel_refused', 'boxnow', ['reason' => \App\Shipments\VoucherMessages::text('shipments.reason.cannot_cancel', 'boxnow')]));
        $this->assertSame('created', $this->row($orderId)->state);

        $this->gateway->answerCancel(ShipmentOutcome::unknown('timeout'));
        $page->callAction('cancelVoucher')->assertNotified(\App\Shipments\VoucherMessages::text('shipments.notify.cancel_pending', 'boxnow'));
        $this->assertSame('cancel_requested', $this->row($orderId)->state);

        $block = $this->block($this->page($orderId));
        $this->assertStringContainsString('data-voucher-state="cancel_requested"', $block);
        $this->assertStringContainsString(e(__('shipments.block.cancel_again')), $block);
        $this->assertStringNotContainsString('data-voucher-form', $block);
    }

    // ---- history ---------------------------------------------------------------------------------------------------------------------------------

    public function test_the_history_lists_time_event_and_source_and_holds_no_personal_data_or_secret(): void
    {
        $orderId = $this->order();
        $this->created($orderId);
        $page = $this->page($orderId);
        $block = $this->block($page);

        $this->assertStringContainsString('data-voucher-history', $block);
        $this->assertStringContainsString(e(__('shipments.event.created')), $block);

        preg_match('/<details[^>]*data-voucher-history.*?<\/details>/s', $block, $m);
        $history = $m[0] ?? '';

        foreach (['Ivan', '888 123', '+359888', 'shop@example', 'Shop Test', self::FAKE_SECRET, 'fake-client-id', '@'] as $needle) {
            $this->assertStringNotContainsString($needle, $history, $needle);
        }
    }

    public function test_more_than_three_history_rows_start_collapsed(): void
    {
        $orderId = $this->order();
        $this->created($orderId);
        $this->gateway->answerCancel(ShipmentOutcome::ok(200));
        $this->page($orderId)->callAction('cancelVoucher');
        $this->gateway->answerCreate(FakeVoucherGateway::created(['2222222222']));
        $this->page($orderId)->set('voucherSize', '1')->call('createVoucher');
        $page = $this->page($orderId);

        preg_match('/<details[^>]*data-voucher-history[^>]*>/s', $this->block($page), $m);
        $this->assertGreaterThan(3, DB::table('shipment_events')->count());
        $this->assertStringNotContainsString(' open', $m[0] ?? '', 'collapsed by default');

        $fresh = $this->order();
        $this->created($fresh);
        preg_match('/<details[^>]*data-voucher-history[^>]*>/s', $this->block($this->page($fresh)), $m);
        $this->assertStringContainsString(' open', $m[0] ?? '', 'a short history is open');
    }

    // ---- permissions ------------------------------------------------------------------------------------------------------------------------

    public function test_a_user_who_cannot_edit_orders_sees_no_buttons_and_every_action_is_refused_on_the_server(): void
    {
        $orderId = $this->order();
        $this->created($orderId);
        $this->staffWithOnly([Permission::ORDER_VIEW]);

        $page = $this->page($orderId);
        $block = $this->block($page);

        $this->assertStringContainsString('data-voucher-state="created"', $block, 'the state is for ORDER_VIEW');
        $this->assertStringNotContainsString('data-voucher-label', $block);
        $this->assertStringNotContainsString('cancelVoucher', $block);
        $this->assertStringNotContainsString('data-voucher-create', $block);

        // a failed request ends that component: one fresh component per attempt
        $this->page($orderId)->call('createVoucher')->assertForbidden();
        $this->get($this->labelUrl($orderId))->assertForbidden();
        // the two Filament actions are hidden for this user, and the cancel / resolve handlers re-check the permission themselves
        $this->page($orderId)->assertActionHidden('cancelVoucher')->assertActionHidden('resolveVoucher');

        // a forged call of the hidden action goes nowhere either
        $this->gateway->answerCancel(ShipmentOutcome::ok(200));
        try {
            $this->page($orderId)->call('mountAction', 'cancelVoucher')->call('callMountedAction');
        } catch (\Throwable) {
            // refused: either way the voucher must be untouched
        }

        $this->assertSame('created', $this->row($orderId)->state);
        $this->assertSame([], $this->gateway->cancels);
    }

    public function test_a_user_who_cannot_edit_orders_does_not_get_the_create_form_either(): void
    {
        $orderId = $this->order();
        $this->staffWithOnly([Permission::ORDER_VIEW]);

        $this->assertStringNotContainsString('data-voucher-form', $this->block($this->page($orderId)));
    }

    public function test_an_unknown_code_is_a_generic_sentence_and_only_the_code_is_logged(): void
    {
        \Illuminate\Support\Facades\Log::spy();

        $this->assertSame(\App\Shipments\VoucherMessages::text('shipments.reason.generic', 'boxnow'), \App\Shipments\VoucherMessages::reason('some_new_code_9'));
        $this->assertSame(\App\Shipments\VoucherMessages::text('shipments.reason.generic', 'boxnow'), \App\Shipments\VoucherMessages::reason('Bad Code <script>'));

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with(\Mockery::any(), ['code' => 'some_new_code_9'])->once();
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with(\Mockery::any(), ['code' => 'malformed'])->once();
    }

    public function test_the_live_state_is_what_the_aggregate_says(): void
    {
        $orderId = $this->order();
        $this->created($orderId);

        $this->assertSame(ShipmentState::CREATED, app(ShipmentRepository::class)->findLiveByOrderId($orderId)?->state());
    }
}
