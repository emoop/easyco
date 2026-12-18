<?php

namespace Tests\Feature\Shipments;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Services\PhoneNumbers;
use App\Shipments\ShipmentDraftVerifier;
use App\Shipments\ShipmentRefusedException;
use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
 * SEC-5d (F7): a module's draft says which order, which courier, how much to collect and to which phone; the core compares each with its own reading of the order BEFORE
 * any lock, row or call (ShipmentDraftVerifier). One test per mismatch; the module is the fixture and its assembler hands back the core's own draft with ONE fact changed.
 */
class ShipmentDraftVerifierTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use FakeModules;
    use InstallsFakeCourierModule;
    use MakesLicenceKeys;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    private int $actorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareCourierShop();
        $this->actorId = (int) $this->actAsPanelAdministrator()->getKey();
    }

    protected function tearDown(): void
    {
        $this->resetFakeModule();
        parent::tearDown();
    }

    private function create(string $orderId): ShipmentResult
    {
        return app(ShipmentService::class)->create($orderId, 'boxnow', '2', '2', self::SENDER, $this->actorId, []);
    }

    private function tamper(string $what, string $value = ''): void
    {
        $this->installCourierModule();
        PointsProvider::$assemblerMode = 'tamper';
        PointsProvider::$tamper = $what;
        PointsProvider::$tamperValue = $value;
    }

    public function test_a_draft_for_another_order_is_refused_and_nothing_is_locked_written_or_called(): void
    {
        $orderId = $this->lockerOrderId();
        $other = $this->lockerOrderId();
        $this->tamper('order', $other);

        $result = $this->create($orderId);

        $this->assertTrue($result->isRefused());
        $this->assertSame(ShipmentResult::REFUSAL_DRAFT_ORDER_MISMATCH, $result->code);
        $this->nothingWasCreated($orderId);
        $this->assertSame(0, DB::table('shipments')->where('order_id', $other)->count(), 'the other order has no attempt either');
        $this->assertNull(DB::table('orders')->where('id', $other)->value('tracking_number'));
    }

    public function test_a_draft_for_another_courier_is_refused(): void
    {
        $orderId = $this->lockerOrderId();
        $this->tamper('carrier', 'econt');

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::REFUSAL_DRAFT_CARRIER_MISMATCH, $result->code);
        $this->nothingWasCreated($orderId);
    }

    public function test_a_draft_that_collects_another_amount_is_refused(): void
    {
        $orderId = $this->lockerOrderId();
        $this->tamper('cod', '100');

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::REFUSAL_DRAFT_COD_MISMATCH, $result->code);
        $this->nothingWasCreated($orderId);
    }

    public function test_a_draft_that_sends_another_phone_is_refused(): void
    {
        $orderId = $this->lockerOrderId();
        $this->tamper('phone', '+359888111222');

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::REFUSAL_DRAFT_PHONE_MISMATCH, $result->code);
        $this->nothingWasCreated($orderId);
    }

    public function test_a_phone_that_is_not_a_number_at_all_is_refused_too(): void
    {
        $orderId = $this->lockerOrderId();
        $this->tamper('phone', 'call me');

        $this->assertSame(ShipmentResult::REFUSAL_DRAFT_PHONE_MISMATCH, $this->create($orderId)->code);
        $this->nothingWasCreated($orderId);
    }

    public function test_the_order_s_own_phone_written_the_way_the_courier_wants_it_passes(): void
    {
        $orderId = $this->lockerOrderId();
        $order = app(OrderRepository::class)->findById($orderId);
        $e164 = PhoneNumbers::parse($order->phone(), $order->country())->e164();
        $this->assertStringStartsWith('+359', $e164);
        $this->tamper('phone', '0'.substr($e164, 4)); // the national form of the SAME number
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::CREATED, $result->kind);
        $this->assertCount(1, $this->gateway->creates);
    }

    public function test_the_core_s_own_draft_passes_and_the_verified_request_is_the_one_sent(): void
    {
        $orderId = $this->lockerOrderId();
        $this->installCourierModule();
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::CREATED, $result->kind);
        $this->assertCount(1, $this->gateway->creates);
        $this->assertSame($orderId, $this->gateway->creates[0]->orderId);
        $this->assertSame(2550, $this->gateway->creates[0]->cashOnDeliveryMinor);
    }

    #[DataProvider('mismatches')]
    public function test_the_verifier_itself_throws_the_named_refusal(string $what, string $value, string $reason): void
    {
        $orderId = $this->lockerOrderId();
        $order = app(OrderRepository::class)->findById($orderId);
        $this->installCourierModule();
        $core = app(\App\Shipments\ShipmentRequestAssembler::class)->assemble($order, 'boxnow', '2', '2', self::SENDER, '');
        $draft = new \Tests\Fixtures\Modules\FakeModule\TamperedDraft($core, $what, $value);

        try {
            app(ShipmentDraftVerifier::class)->verify($draft, $order, $orderId, 'boxnow', 1);
            $this->fail('the draft must be refused');
        } catch (ShipmentRefusedException $e) {
            $this->assertSame($reason, $e->reason);
        }

        $this->assertNotNull(app(ShipmentDraftVerifier::class)->verify($core, $order, $orderId, 'boxnow', 1), 'the untouched draft passes');
    }

    /** @return array<string, array{string, string, string}> */
    public static function mismatches(): array
    {
        return [
            'order' => ['order', 'ORD-NOT-THIS-ONE', ShipmentResult::REFUSAL_DRAFT_ORDER_MISMATCH],
            'carrier' => ['carrier', 'speedy', ShipmentResult::REFUSAL_DRAFT_CARRIER_MISMATCH],
            'cod' => ['cod', '1', ShipmentResult::REFUSAL_DRAFT_COD_MISMATCH],
            'phone' => ['phone', '+359888000111', ShipmentResult::REFUSAL_DRAFT_PHONE_MISMATCH],
        ];
    }

    // ---- ViewOrder::createVoucher(): the same rule as the page ---------------------------------------------------------------------------

    public function test_a_street_address_order_with_a_module_that_did_not_open_address_orders_is_refused_and_nothing_is_written(): void
    {
        $orderId = $this->addressOrderId();
        $this->installCourierModule(address: false);
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $page = Livewire::test(ViewOrder::class, ['record' => $orderId]);
        $this->assertStringNotContainsString('data-voucher-block', $page->html(), 'the page itself shows no form');

        $page->set('voucherInput', ['weight' => '1'])->call('createVoucher');

        $this->nothingWasCreated($orderId);
        $this->assertSame(0, PointsProvider::$assembled, 'not even the module\'s assembler was asked');
    }

    public function test_the_same_order_is_accepted_when_the_module_opens_address_orders(): void
    {
        $orderId = $this->addressOrderId();
        $this->installCourierModule(address: true);
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        Livewire::test(ViewOrder::class, ['record' => $orderId])->set('voucherInput', ['weight' => '1'])->call('createVoucher');

        // The core's assembler refuses an address order (it is BOX NOW's locker assembler), so no attempt exists: what matters here is that the call went THROUGH to the module.
        $this->assertSame(1, PointsProvider::$assembled, 'the guard let the click through to the module\'s assembler');
    }

    public function test_an_order_that_is_not_confirmed_is_refused_by_the_call_even_though_a_button_could_be_forged(): void
    {
        $orderId = $this->lockerOrderId();
        DB::table('orders')->where('id', $orderId)->update(['status' => OrderStatus::SHIPPED->value]);
        $this->installCourierModule();

        Livewire::test(ViewOrder::class, ['record' => $orderId])->set('voucherInput', ['weight' => '1'])->call('createVoucher');

        $this->nothingWasCreated($orderId);
    }
}
