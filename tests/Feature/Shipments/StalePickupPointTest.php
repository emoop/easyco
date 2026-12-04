<?php

namespace Tests\Feature\Shipments;

use App\Orders\OrderAttention;
use App\Services\OrderDeliveryChange;
use App\Services\OrderEditor;
use App\Services\OrderPromotionCodeChange;
use App\Services\OrderStatusChanger;
use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use DateTimeImmutable;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderDeliveryType;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\TestCase;

/**
 * COUR-2c stage 1 (order-delivery-edit-design.md §0.1): an order's `order_pickup_points` row never outlives the delivery it describes, and a voucher
 * is never opened for an order that was edited while the voucher was being prepared.
 */
class StalePickupPointTest extends TestCase
{
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    private const SENDER = ['sender_name' => 'Shop Test Ltd', 'sender_phone' => '+359 2 123 4567', 'sender_email' => 'shop@example.test'];

    private FakeVoucherGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableBoxNow();
        $this->gateway = new FakeVoucherGateway;
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), $this->gateway);
    }

    private function order(): string
    {
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: OrderStatus::CONFIRMED, settle: false)['orderId'];
        $this->deliverToPickupPoint($orderId);
        $this->pointRow($orderId);

        $payment = Payment::create($orderId, 'cash_on_delivery', Money::fromMinorUnits(2550, 'EUR'), PaymentStatus::PENDING);
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));
        app(PaymentRepository::class)->save($payment);

        return $orderId;
    }

    private function pointRow(string $orderId, string $carrier = 'boxnow', string $reference = '5365'): void
    {
        DB::table('order_pickup_points')->insert([
            'order_id' => $orderId, 'point_id' => null, 'carrier_code' => $carrier, 'external_ref' => $reference, 'kind' => 'locker',
            'name' => 'Test Locker 1', 'address_line' => 'Test street 1', 'settlement_name' => 'Sofia', 'postcode' => '1000', 'created_at' => now(),
        ]);
    }

    private function hasPointRow(string $orderId): bool
    {
        return DB::table('order_pickup_points')->where('order_id', $orderId)->exists();
    }

    /** The edit dialog's whole delivery snapshot: the order's present one with the given fields replaced. */
    private function editDelivery(string $orderId, array $with): void
    {
        $order = app(OrderRepository::class)->findById($orderId);
        $type = $with['deliveryType'] ?? OrderDeliveryType::PICKUP_POINT;
        $pickup = $type === OrderDeliveryType::PICKUP_POINT;

        $change = new OrderDeliveryChange(...($with + [
            'deliveryType' => $type,
            'recipientFirstName' => $order->recipientFirstName(),
            'recipientLastName' => $order->recipientLastName(),
            'phone' => $order->phone(),
            'country' => 'BG',
            'city' => $pickup ? null : 'Sofia',
            'addressLine1' => $pickup ? null : 'Vitosha Blvd 1',
            'carrierCode' => 'boxnow',
            'pickupPointReference' => $pickup ? '5365' : null,
            'settlement' => $pickup ? 'Sofia' : null,
        ]));

        app(OrderEditor::class)->apply($orderId, $order->editRevision(), [], $change, OrderPromotionCodeChange::unchanged(), '1', 'Staff', null, new DateTimeImmutable);
    }

    private function create(string $orderId): ShipmentResult
    {
        return app(ShipmentService::class)->create($orderId, 'boxnow', '2', '2', self::SENDER, 7);
    }

    private function assertRefusedWithoutACall(ShipmentResult $result, string $code): void
    {
        $this->assertTrue($result->isRefused());
        $this->assertSame($code, $result->code);
        $this->assertSame([], $this->gateway->creates, 'the courier is not called');
        $this->assertSame(0, DB::table('shipments')->count(), 'no attempt row');
    }

    // ---- the crossing -------------------------------------------------------------------------------------------------------------------------

    public function test_an_edit_committed_between_building_the_draft_and_writing_the_attempt_refuses_the_voucher(): void
    {
        $orderId = $this->order();
        $inner = $this->raceAfterTheDraft(fn () => $this->editDelivery($orderId, ['recipientFirstName' => 'Maria']));

        $this->assertRefusedWithoutACall($this->create($orderId), ShipmentResult::REFUSAL_ORDER_CHANGED);
        $this->assertNull($inner->findLiveByOrderId($orderId));
        $this->assertSame('Maria', app(OrderRepository::class)->findById($orderId)->recipientFirstName(), 'the edit stands');

        // The next try reads the edited order and goes through, with the new name.
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->assertSame(ShipmentResult::CREATED, $this->create($orderId)->kind);
        $this->assertStringStartsWith('Maria', $this->gateway->creates[0]->recipientName);
    }

    public function test_an_order_cancelled_between_building_the_draft_and_writing_the_attempt_gets_no_voucher(): void
    {
        $orderId = $this->order();
        $inner = $this->raceAfterTheDraft(fn () => app(OrderStatusChanger::class)->cancel($orderId, new DateTimeImmutable));

        $this->assertRefusedWithoutACall($this->create($orderId), ShipmentResult::REFUSAL_ORDER_NOT_CONFIRMED);
        $this->assertSame(OrderStatus::CANCELLED, app(OrderRepository::class)->findById($orderId)->status(), 'the cancel stands');
        $this->assertNull($inner->findLiveByOrderId($orderId), 'nothing for VoucherAutoCancel to cancel');
        $this->assertSame([], $this->gateway->cancels);
    }

    /**
     * create() asks for the next attempt number once AFTER the draft is built and BEFORE the attempt's transaction: `$meanwhile` lands exactly there.
     * Returns the real repository.
     */
    private function raceAfterTheDraft(\Closure $meanwhile): ShipmentRepository
    {
        $inner = app(ShipmentRepository::class);

        $racing = new class($inner, $meanwhile) implements ShipmentRepository
        {
            private bool $raced = false;

            public function __construct(private readonly ShipmentRepository $inner, private readonly \Closure $meanwhile) {}

            public function nextAttemptFor(string $orderId): int
            {
                if (! $this->raced) {
                    $this->raced = true;
                    ($this->meanwhile)();
                }

                return $this->inner->nextAttemptFor($orderId);
            }

            public function save(Shipment $shipment): void
            {
                $this->inner->save($shipment);
            }

            public function findById(string $id): ?Shipment
            {
                return $this->inner->findById($id);
            }

            public function findLiveByOrderId(string $orderId): ?Shipment
            {
                return $this->inner->findLiveByOrderId($orderId);
            }

            public function findByOrderId(string $orderId): array
            {
                return $this->inner->findByOrderId($orderId);
            }
        };
        $this->app->instance(ShipmentRepository::class, $racing);

        return $inner;
    }

    public function test_the_refusal_has_its_sentence_in_both_languages(): void
    {
        $this->assertSame('The order was changed while the voucher was being prepared. Open the order again.', __('shipments.reason.order_changed', [], 'en'));
        $this->assertSame('Поръчката беше променена, докато ваучерът се подготвяше. Отворете поръчката отново.', __('shipments.reason.order_changed', [], 'bg'));
    }

    // ---- the editor ---------------------------------------------------------------------------------------------------------------------------

    public function test_a_locker_order_edited_to_an_address_loses_its_point_and_gets_no_voucher(): void
    {
        $orderId = $this->order();

        $this->editDelivery($orderId, ['deliveryType' => OrderDeliveryType::STREET_ADDRESS]);

        $this->assertFalse($this->hasPointRow($orderId));
        $this->assertRefusedWithoutACall($this->create($orderId), ShipmentResult::REFUSAL_NOT_A_LOCKER_ORDER);
    }

    public function test_a_recipient_and_phone_edit_keeps_the_point(): void
    {
        $orderId = $this->order();

        $this->editDelivery($orderId, ['recipientFirstName' => 'Maria', 'phone' => '+359887654321']);

        $this->assertTrue($this->hasPointRow($orderId));
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->assertSame(ShipmentResult::CREATED, $this->create($orderId)->kind);
        $this->assertSame('5365', $this->gateway->creates[0]->pickupPointReference);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function movedDestinations(): array
    {
        return [
            'another courier' => [['carrierCode' => 'speedy']],
            'another point reference' => [['pickupPointReference' => '7777']],
            'a described point instead of a listed one' => [['pickupPointReference' => null, 'pickupPointAddress' => 'Locker by the station']],
        ];
    }

    #[DataProvider('movedDestinations')]
    public function test_an_edit_that_moves_the_destination_removes_the_point(array $with): void
    {
        $orderId = $this->order();

        $this->editDelivery($orderId, $with);

        $this->assertFalse($this->hasPointRow($orderId));
    }

    // ---- leftover rows (written before the editor removed them) -------------------------------------------------------------------------------

    /** @return array<string, array{array<string, ?string>}> the order's columns that no longer match its boxnow / 5365 row */
    public static function leftovers(): array
    {
        return [
            'a street order' => [['delivery_type' => 'street_address', 'pickup_point_reference' => null, 'settlement' => null, 'city' => 'Sofia', 'address_line_1' => 'Vitosha Blvd 1']],
            'another courier' => [['carrier_code' => 'speedy']],
            'another reference' => [['pickup_point_reference' => '7777']],
            'a described point' => [['pickup_point_reference' => null, 'pickup_point_address' => 'Locker by the station']],
        ];
    }

    #[DataProvider('leftovers')]
    public function test_the_voucher_does_not_trust_a_leftover_row(array $columns): void
    {
        $orderId = $this->order();
        DB::table('orders')->where('id', $orderId)->update($columns);

        $this->assertRefusedWithoutACall($this->create($orderId), ShipmentResult::REFUSAL_NOT_A_LOCKER_ORDER);
    }

    #[DataProvider('leftovers')]
    public function test_a_closed_office_is_not_raised_from_a_leftover_row(array $columns): void
    {
        DB::table('shipping_pickup_points')->insert(['carrier_code' => 'boxnow', 'external_ref' => '5365', 'kind' => 'locker', 'name' => 'Closed', 'settlement_name' => 'Sofia', 'address_line' => 'x', 'is_active' => 0]);
        $orderId = $this->order();
        $attention = app(OrderAttention::class);
        $this->assertSame([OrderAttention::OFFICE_CLOSED], $attention->forOrder($orderId), 'while the row matches');

        DB::table('orders')->where('id', $orderId)->update($columns);

        $this->assertSame([], $attention->forOrder($orderId));
    }

    // ---- the listing --------------------------------------------------------------------------------------------------------------------------

    public function test_the_command_lists_only_the_ids_of_mismatched_orders_and_changes_nothing(): void
    {
        $matching = $this->order();
        $stale = [];

        foreach (self::leftovers() as [$columns]) {
            $orderId = $this->order();
            DB::table('orders')->where('id', $orderId)->update($columns);
            $stale[] = $orderId;
        }

        $anonymised = $this->order();
        DB::table('orders')->where('id', $anonymised)->update(['status' => 'delivered', 'anonymised_at' => now()]);
        DB::table('order_pickup_points')->where('order_id', $anonymised)->update(['external_ref' => null]);

        $before = [DB::table('order_pickup_points')->orderBy('id')->get()->toArray(), DB::table('orders')->orderBy('id')->get()->toArray()];

        $this->assertSame(0, Artisan::call('orders:stale-pickup-points'));

        $lines = array_values(array_filter(array_map('trim', explode("\n", Artisan::output()))));
        $this->assertSame(
            ['Orders with a pick-up point row that no longer matches: 4 (read only, nothing was changed).', ...array_map(static fn (string $id): string => 'order '.$id, $stale)],
            $lines,
        );
        $this->assertNotContains('order '.$matching, $lines);
        $this->assertEquals($before, [DB::table('order_pickup_points')->orderBy('id')->get()->toArray(), DB::table('orders')->orderBy('id')->get()->toArray()]);
    }
}
