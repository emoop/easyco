<?php

namespace Tests\Feature\Shipments;

use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\TestCase;

/**
 * COUR-3a.6 part A: the parcel item value is the order's ITEMS SUBTOTAL (price x quantity per line with the line's own discount; BEFORE an order-level
 * discount such as a promo code; WITHOUT delivery), for a COD and a prepaid order alike; the money the customer pays (COD) is unchanged. No network.
 */
class ShipmentItemValueTest extends TestCase
{
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    private FakeVoucherGateway $gateway;

    private const SENDER = ['sender_name' => 'Shop Test Ltd', 'sender_phone' => '+359 2 123 4567', 'sender_email' => 'shop@example.test'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableBoxNow();
        $this->gateway = new FakeVoucherGateway;
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), $this->gateway);
    }

    /** @param list<array<string, int>> $lines */
    private function order(array $lines, int $shipping, ?int $cod): string
    {
        $orderId = $this->refundableOrder($lines, status: OrderStatus::CONFIRMED, shippingMinor: $shipping, settle: false)['orderId'];
        $this->deliverToPickupPoint($orderId);
        DB::table('order_pickup_points')->insert([
            'order_id' => $orderId, 'point_id' => null, 'carrier_code' => 'boxnow', 'external_ref' => '5365', 'kind' => 'locker',
            'name' => 'Test Locker 1', 'address_line' => 'Test street 1', 'settlement_name' => 'Sofia', 'postcode' => '1000', 'created_at' => now(),
        ]);

        if ($cod !== null) {
            $payment = Payment::create($orderId, 'cash_on_delivery', Money::fromMinorUnits($cod, 'EUR'), PaymentStatus::PENDING);
            $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));
            app(PaymentRepository::class)->save($payment);
        }

        return $orderId;
    }

    private function sent(string $orderId): \EasyCo\Shipping\Carrier\ShipmentRequest
    {
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $result = app(ShipmentService::class)->create($orderId, 'boxnow', '2', '2', self::SENDER, 7);
        $this->assertSame(ShipmentResult::CREATED, $result->kind);

        return $this->gateway->creates[0];
    }

    public function test_a_promo_code_does_not_lower_the_item_value_but_the_customer_still_pays_the_discounted_total(): void
    {
        // items 50.00, promo -5.00, delivery 0.00, total 45.00
        $orderId = $this->order([['quantity' => 2, 'unit' => 2500, 'discount' => 500]], 0, 4500);

        $request = $this->sent($orderId);

        $this->assertSame(5000, $request->goodsValueMinor);
        $this->assertSame(4500, $request->cashOnDeliveryMinor);
        $this->assertSame(5000, (int) json_decode((string) DB::table('shipments')->where('order_id', $orderId)->value('request_snapshot'), true)['goods_value_minor']);
    }

    public function test_the_line_level_discount_is_inside_the_item_value(): void
    {
        // the line already sells at its discounted price 22.50 x 2 = 45.00 (the subtotal the order shows)
        $orderId = $this->order([['quantity' => 2, 'unit' => 2250]], 0, 4500);

        $this->assertSame(4500, $this->sent($orderId)->goodsValueMinor);
    }

    public function test_paid_delivery_is_not_in_the_item_value_but_is_in_the_collected_amount(): void
    {
        // items 50.00, promo -5.00, delivery 3.00, total 48.00
        $orderId = $this->order([['quantity' => 2, 'unit' => 2500, 'discount' => 500]], 300, 4800);

        $request = $this->sent($orderId);

        $this->assertSame(5000, $request->goodsValueMinor);
        $this->assertSame(4800, $request->cashOnDeliveryMinor);
    }

    public function test_a_prepaid_order_carries_the_same_item_value_and_no_collected_amount(): void
    {
        $orderId = $this->order([['quantity' => 2, 'unit' => 2500, 'discount' => 500]], 300, null);

        $request = $this->sent($orderId);

        $this->assertSame(5000, $request->goodsValueMinor);
        $this->assertNull($request->cashOnDeliveryMinor);
    }
}
