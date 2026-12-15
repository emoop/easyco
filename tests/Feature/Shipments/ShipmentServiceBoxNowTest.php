<?php

namespace Tests\Feature\Shipments;

use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use DateTimeImmutable;
use EasyCo\CourierBoxNow\BoxNowGateway;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Contracts\ShipmentVoucherGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\TestCase;

/**
 * COUR-3a.4: the REAL BoxNowGateway behind the service, through the real allowlisted client, with Http faked (no request leaves the machine).
 * Proves the wiring (container binding, credentials, prefix in the body and in the label path, the lookup).
 */
class ShipmentServiceBoxNowTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    private const SENDER = ['sender_name' => 'Shop Test Ltd', 'sender_phone' => '+359 2 123 4567', 'sender_email' => 'shop@example.test'];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->enableBoxNow();
        $this->actorId = (int) $this->actAsPanelAdministrator()->getKey();
    }

    private int $actorId;

    private function order(): string
    {
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: OrderStatus::CONFIRMED, settle: false)['orderId'];
        $this->deliverToPickupPoint($orderId);
        DB::table('order_pickup_points')->insert([
            'order_id' => $orderId, 'point_id' => null, 'carrier_code' => 'boxnow', 'external_ref' => '5365', 'kind' => 'locker',
            'name' => 'Test Locker 1', 'address_line' => 'Test street 1', 'settlement_name' => 'Sofia', 'postcode' => '1000', 'created_at' => now(),
        ]);
        $payment = Payment::create($orderId, 'cash_on_delivery', Money::fromMinorUnits(2550, 'EUR'), PaymentStatus::PENDING);
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));
        app(PaymentRepository::class)->save($payment);
        app(SiteSettingsRepository::class)->set('couriers.boxnow.order_number_prefix', 'TEST');

        return $orderId;
    }

    private function service(): ShipmentService
    {
        return app(ShipmentService::class);
    }

    public function test_the_real_gateway_is_what_the_container_binds(): void
    {
        $this->assertInstanceOf(BoxNowGateway::class, app(CarrierRegistration::vouchersKey('boxnow')));
        $this->assertInstanceOf(ShipmentVoucherGateway::class, app(CarrierRegistration::vouchersKey('boxnow')));
    }

    public function test_a_voucher_is_created_with_the_prefixed_number_and_its_label_is_fetched_by_the_stored_one(): void
    {
        $orderId = $this->order();
        Http::fake([
            '*/api/v1/auth-sessions' => Http::response(['access_token' => 'fake-token-for-tests-only', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            '*/api/v1/delivery-requests' => Http::response(['id' => 'REQ-1', 'parcels' => [['id' => '1234567890']]]),
            '*/label.pdf' => Http::response("%PDF-1.4\nfake", 200, ['Content-Type' => 'application/pdf']),
        ]);

        $result = $this->service()->create($orderId, 'boxnow', '2', '2', self::SENDER, $this->actorId);

        $this->assertSame(ShipmentResult::CREATED, $result->kind);
        Http::assertSent(function (Request $request) use ($orderId): bool {
            if (! str_ends_with($request->url(), '/api/v1/delivery-requests')) {
                return false;
            }

            $body = $request->data();

            return $body['orderNumber'] === 'TEST'.$orderId.'-1'
                && $body['items'][0]['id'] === 'TEST'.$orderId.'-1-1'
                && $body['paymentMode'] === 'cod' && $body['amountToBeCollected'] === '25.50'
                && $body['allowReturn'] === true
                && $body['destination']['locationId'] === '5365'
                && $request->hasHeader('Authorization', 'Bearer fake-token-for-tests-only');
        });
        $this->assertSame('1234567890', DB::table('orders')->where('id', $orderId)->value('tracking_number'));

        // The merchant changes the prefix later: the old shipment still uses the one it was made with.
        app(SiteSettingsRepository::class)->set('couriers.boxnow.order_number_prefix', 'LIVE');
        $label = $this->service()->label((string) DB::table('shipments')->where('order_id', $orderId)->value('id'));

        $this->assertSame(ShipmentResult::LABEL, $label->kind);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api-stage.boxnow.bg/api/v1/delivery-requests/TEST'.$orderId.'-1/label.pdf');
    }

    public function test_a_timed_out_create_is_unknown_and_the_lookup_skips_a_cancelled_parcel_then_finds_a_live_one(): void
    {
        $orderId = $this->order();
        Http::fake([
            '*/api/v1/auth-sessions' => Http::response(['access_token' => 'fake-token-for-tests-only', 'expires_in' => 3600]),
            '*/api/v1/delivery-requests' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
        ]);

        $result = $this->service()->create($orderId, 'boxnow', '1', '2', self::SENDER);

        $this->assertSame(ShipmentResult::UNKNOWN, $result->kind);
        $id = (string) DB::table('shipments')->where('order_id', $orderId)->value('id');
        $number = 'TEST'.$orderId.'-1';

        $this->freshHttp();
        Http::fake([
            '*/api/v1/auth-sessions' => Http::response(['access_token' => 'fake-token-for-tests-only', 'expires_in' => 3600]),
            '*/api/v1/parcels*' => Http::response(['data' => [['id' => '1111111111', 'deliveryRequest' => ['orderNumber' => $number], 'state' => 'canceled']]]),
        ]);
        $this->assertSame(ShipmentResult::STILL_UNKNOWN, $this->service()->resolveUnknown($id)->kind, 'only a canceled parcel: none found');
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/api/v1/parcels?orderNumber='.$number) || ($request->data()['orderNumber'] ?? null) === $number || str_contains(urldecode($request->url()), 'orderNumber='.$number));

        $this->freshHttp();
        Http::fake([
            '*/api/v1/auth-sessions' => Http::response(['access_token' => 'fake-token-for-tests-only', 'expires_in' => 3600]),
            '*/api/v1/parcels*' => Http::response(['data' => [
                ['id' => '1111111111', 'deliveryRequest' => ['orderNumber' => $number], 'state' => 'canceled'],
                ['id' => '2222222222', 'deliveryRequest' => ['orderNumber' => $number], 'state' => 'in-transit'],
            ]]),
        ]);
        $resolved = $this->service()->resolveUnknown($id);

        $this->assertSame(ShipmentResult::CREATED, $resolved->kind);
        $this->assertSame('2222222222', DB::table('shipments')->where('id', $id)->value('tracking_number'));
        $this->assertSame('2222222222', DB::table('orders')->where('id', $orderId)->value('tracking_number'));
    }

    private function freshHttp(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        app(\EasyCo\Shipping\Contracts\TokenStore::class)->forget(hash('sha256', 'boxnow|test|fake-client-id'));
    }

    public function test_no_secret_or_contact_is_stored_anywhere_after_a_create(): void
    {
        $orderId = $this->order();
        Http::fake([
            '*/api/v1/auth-sessions' => Http::response(['access_token' => 'fake-token-for-tests-only', 'expires_in' => 3600]),
            '*/api/v1/delivery-requests' => Http::response(['id' => 'REQ-1', 'parcels' => [['id' => '1234567890']], 'customer' => ['name' => 'Ivan Ivanov', 'email' => 'buyer@example.com']]),
        ]);

        $this->service()->create($orderId, 'boxnow', '2', '2', self::SENDER);

        $row = (string) json_encode(DB::table('shipments')->where('order_id', $orderId)->first());

        foreach (['fake-token-for-tests-only', self::FAKE_SECRET, 'Ivan', 'buyer@', '+359888', 'shop@example', 'Shop Test'] as $needle) {
            $this->assertStringNotContainsString($needle, $row, $needle);
        }

        $cached = (string) json_encode(DB::table('cache')->get());
        $this->assertStringNotContainsString('fake-token-for-tests-only', $cached, 'the cached token is encrypted');
    }
}
