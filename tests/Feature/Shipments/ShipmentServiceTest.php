<?php

namespace Tests\Feature\Shipments;

use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\CollectOnDelivery;
use App\Shipments\ShipmentRefusedException;
use App\Shipments\ShipmentResult;
use App\Shipments\VoucherBlock;
use App\Shipments\ShipmentService;
use ArrayObject;
use DateTimeImmutable;
use EasyCo\Extensibility\Hook;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Payment\Tests\CapturedPayment;
use EasyCo\Pricing\Money;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\CreatedParcel;
use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Enums\ShipmentState;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipments\ShipmentParcelSpec;
use EasyCo\Shipments\ShipmentSpec;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\ShipmentOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\Support\FakeOnlinePayment;
use Tests\TestCase;

/**
 * COUR-3a.4 (courier-integration-design.md §15.4, §15.13): ShipmentService against a FAKE voucher gateway. No network. The orders are real rows, the
 * shipments go through the real repository and the real tables.
 */
class ShipmentServiceTest extends TestCase
{
    use ActsAsMailStaff;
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
        // SEC-5d: the order's tracking number is written only for a staff member who holds ORDER_MANAGE: the one who clicked
        $this->actorId = (int) $this->actAsPanelAdministrator()->getKey();
    }

    private int $actorId;

    private function service(): ShipmentService
    {
        return app(ShipmentService::class);
    }

    /** @param array{status?: OrderStatus, method?: string|null, locker?: bool, cod?: int, shipping?: int} $o */
    private function order(array $o = []): string
    {
        $built = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: $o['status'] ?? OrderStatus::CONFIRMED, shippingMinor: $o['shipping'] ?? 0, settle: false);
        $orderId = $built['orderId'];

        if ($o['locker'] ?? true) {
            $this->deliverToPickupPoint($orderId);
            DB::table('order_pickup_points')->insert([
                'order_id' => $orderId, 'point_id' => null, 'carrier_code' => 'boxnow', 'external_ref' => '5365', 'kind' => 'locker',
                'name' => 'Test Locker 1', 'address_line' => 'Test street 1', 'settlement_name' => 'Sofia', 'postcode' => '1000', 'created_at' => now(),
            ]);
        }

        $method = array_key_exists('method', $o) ? $o['method'] : 'cash_on_delivery';

        if ($method !== null) {
            $this->payment($orderId, $method, $o['cod'] ?? 2550);
        }

        return $orderId;
    }

    private function payment(string $orderId, string $method, int $amount, bool $settle = false): Payment
    {
        $payment = Payment::create($orderId, $method, Money::fromMinorUnits($amount, 'EUR'), PaymentStatus::PENDING);
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));

        if ($settle) {
            $payment->confirm(new DateTimeImmutable('2026-09-28 09:30:00'));
        }

        app(PaymentRepository::class)->save($payment);

        return $payment;
    }

    private function create(string $orderId, string $size = '2'): ShipmentResult
    {
        return $this->service()->create($orderId, 'boxnow', $size, '2', self::SENDER, $this->actorId);
    }

    private function shipmentRow(string $orderId): ?object
    {
        return DB::table('shipments')->where('order_id', $orderId)->orderByDesc('attempt')->first();
    }

    private function trackingOf(string $orderId): ?string
    {
        $value = DB::table('orders')->where('id', $orderId)->value('tracking_number');

        return $value === null ? null : (string) $value;
    }

    private function statusOf(string $orderId): string
    {
        return (string) DB::table('orders')->where('id', $orderId)->value('status');
    }

    /** @return ArrayObject<int, list<mixed>> */
    private function capture(string $hook): ArrayObject
    {
        $seen = new ArrayObject;
        Hook::action($hook, function (mixed ...$args) use ($seen): void {
            $seen[] = $args;
        });

        return $seen;
    }

    private function setPrefix(string $prefix): void
    {
        app(SiteSettingsRepository::class)->set('couriers.boxnow.order_number_prefix', $prefix);
    }

    private function eventNames(string $shipmentId): array
    {
        return DB::table('shipment_events')->where('shipment_id', $shipmentId)->orderBy('id')->pluck('transition')->all();
    }

    /** A created shipment with the given parcel ids, stored through the repository. */
    private function createdShipment(string $orderId, array $parcelIds = ['1111111111']): Shipment
    {
        $spec = new ShipmentSpec(
            destinationKind: DestinationKind::LOCKER,
            currency: 'EUR',
            parcels: array_map(static fn (): ShipmentParcelSpec => new ShipmentParcelSpec(1000, 2), $parcelIds),
            destinationRef: '5365',
            originRef: '2',
            serviceCode: 'locker',
            requestSnapshot: ['courier' => 'boxnow', 'order_number_prefix' => 'TEST', 'order_number' => 'TEST'.$orderId.'-1'],
        );
        $shipment = Shipment::request($orderId, 1, 'boxnow', $spec, 7, new DateTimeImmutable);
        app(ShipmentRepository::class)->save($shipment);
        $shipment->markCreated('REQ-9', $parcelIds[0], array_map(static fn (string $id, int $i): CreatedParcel => new CreatedParcel($i + 1, $id, $id), $parcelIds, array_keys($parcelIds)), new DateTimeImmutable);
        app(ShipmentRepository::class)->save($shipment);

        return $shipment;
    }

    // ---- create: the good path --------------------------------------------------------------------------------------------------------------

    public function test_a_created_voucher_is_stored_and_its_number_goes_to_the_order_once(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $created = $this->capture('shipment.created');
        $tracking = $this->capture('order.tracking_recorded');

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::CREATED, $result->kind);
        $this->assertTrue($result->trackingRecorded);
        $row = $this->shipmentRow($orderId);
        $this->assertSame('created', $row->state);
        $this->assertSame('REQ-1', $row->external_id);
        $this->assertSame('1234567890', $row->tracking_number);
        $this->assertSame('1234567890', $this->trackingOf($orderId));
        $this->assertSame(1, DB::table('order_events')->where('order_id', $orderId)->where('type', 'tracking_recorded')->count(), 'written once');
        $this->assertCount(1, $tracking);
        $this->assertSame('shipment_created', $tracking[0][4]);
        $this->assertCount(1, $created);
        $this->assertSame('click', $created[0][1]);
        $this->assertSame('confirmed', $this->statusOf($orderId), 'the order status is never touched');
        $this->assertSame(['created'], $this->eventNames((string) $row->id));
        $this->assertNull($row->label_path, 'no label is stored');
    }

    public function test_the_request_goes_to_the_gateway_with_the_order_facts_and_the_prefix(): void
    {
        $orderId = $this->order();
        $this->setPrefix('TEST');
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $this->create($orderId, '3');

        $request = $this->gateway->creates[0];
        $this->assertSame($orderId.'-1', $request->idempotencyReference);
        $this->assertSame('5365', $request->pickupPointReference);
        $this->assertSame('2', $request->originRef);
        $this->assertSame('+359888123456', $request->recipientPhone);
        $this->assertSame('Ivan Ivanov', $request->recipientName);
        $this->assertSame('buyer@example.com', $request->recipientEmail);
        $this->assertSame(2550, $request->cashOnDeliveryMinor);
        $this->assertSame(2550, $request->goodsValueMinor);
        $this->assertSame('3', $request->parcels[0]->sizeCode);
        $this->assertSame(1000, $request->parcels[0]->weightGrams, 'unknown weight: the one fallback constant');
        $this->assertSame('TEST', $request->options['order_number_prefix']);
        $this->assertSame('Shop Test Ltd', $request->originContactName);
    }

    public function test_the_snapshot_is_written_before_the_call_and_holds_courier_size_prefix_number_and_amounts_but_no_contact(): void
    {
        $orderId = $this->order();
        $this->setPrefix('TEST');
        $seen = new ArrayObject;
        $this->gateway->onCreate = function () use ($orderId, $seen): void {
            $row = DB::table('shipments')->where('order_id', $orderId)->first();
            $seen['state'] = $row?->state;
            $seen['snapshot'] = $row === null ? null : json_decode((string) $row->request_snapshot, true);
            $seen['tracking'] = $this->trackingOf($orderId);
        };
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $this->create($orderId, '2');

        $this->assertSame('requesting', $seen['state'], 'the attempt exists, in requesting, when the courier is called');
        $this->assertNull($seen['tracking']);
        $expected = [
            'courier' => 'boxnow',
            'reference' => $orderId.'-1',
            'order_number_prefix' => 'TEST',
            'order_number' => 'TEST'.$orderId.'-1',
            'size_code' => '2',
            'currency' => 'EUR',
            'cod_minor' => 2550,
            'declared_value_minor' => 2550,
            'goods_value_minor' => 2550,
            'weight_grams' => 1000,
            'destination_ref' => '5365',
            'origin_ref' => '2',
        ];
        $actual = $seen['snapshot'];
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual, 'MySQL keeps JSON keys sorted: compared sorted');

        $stored = (string) DB::table('shipments')->where('order_id', $orderId)->value('request_snapshot');

        foreach (['Ivan', 'Ivanov', '888', 'buyer@', 'Shop Test', 'shop@example'] as $personal) {
            $this->assertStringNotContainsString($personal, $stored, $personal);
        }
    }

    public function test_an_empty_prefix_is_stored_as_an_empty_string(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $this->create($orderId);

        $snapshot = json_decode((string) $this->shipmentRow($orderId)->request_snapshot, true);
        $this->assertSame('', $snapshot['order_number_prefix']);
        $this->assertSame($orderId.'-1', $snapshot['order_number']);
    }

    public function test_a_prepaid_order_has_no_cod(): void
    {
        $orderId = $this->order(['method' => null]);
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $this->create($orderId);

        $this->assertNull($this->gateway->creates[0]->cashOnDeliveryMinor);
        $row = $this->shipmentRow($orderId);
        $this->assertNull($row->cod_minor);
        $this->assertSame(0, (int) $row->declared_value_minor);
    }

    public function test_the_tracking_number_is_refused_by_the_recorder_after_the_status_moved_but_the_voucher_stays_created(): void
    {
        $orderId = $this->order();
        $this->gateway->onCreate = function () use ($orderId): void {
            DB::table('orders')->where('id', $orderId)->update(['status' => 'delivered']);
        };
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::CREATED, $result->kind);
        $this->assertFalse($result->trackingRecorded);
        $this->assertNull($this->trackingOf($orderId));
    }

    // ---- create: failures -----------------------------------------------------------------------------------------------------------------

    #[DataProvider('failedCodes')]
    public function test_a_failed_answer_is_recorded_with_its_closed_code_and_allows_a_new_attempt(string $code): void
    {
        $orderId = $this->order();
        $failed = $this->capture('shipment.creation_failed');
        $this->gateway->answerCreate(ShipmentOutcome::failed($code, 'p400', 400, ['reference' => 'x'], ['status' => 400, 'error_code' => 'p400']))
            ->answerCreate(FakeVoucherGateway::created());

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::FAILED, $result->kind);
        $this->assertSame($code, $result->code);
        $row = $this->shipmentRow($orderId);
        $this->assertSame('failed', $row->state);
        $this->assertSame($code, $row->error_code);
        $this->assertNull($this->trackingOf($orderId));
        $this->assertSame('p400', json_decode((string) $row->response_snapshot, true)['courier_code']);
        $this->assertCount(1, $failed);
        $this->assertSame('failed', $failed[0][1]);

        $again = $this->create($orderId);
        $this->assertSame(ShipmentResult::CREATED, $again->kind, 'a failed attempt never blocks the next one');
        $this->assertSame(2, (int) $this->shipmentRow($orderId)->attempt);
    }

    public static function failedCodes(): array
    {
        return [['cod_not_allowed'], ['locker_unavailable'], ['account_overdue'], ['rejected'], ['courier_unavailable'], ['auth_failed']];
    }

    public function test_a_local_refusal_of_the_gateway_is_recorded_as_a_failed_attempt_for_the_audit_trail(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(ShipmentOutcome::failed('rejected', 'field_too_long'));

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::FAILED, $result->kind);
        $row = $this->shipmentRow($orderId);
        $this->assertSame('failed', $row->state);
        $this->assertSame('rejected', $row->error_code);
        $this->assertSame('field_too_long', json_decode((string) $row->response_snapshot, true)['courier_code']);
        $this->assertSame(['failed'], $this->eventNames((string) $row->id));
    }

    public function test_an_unknown_answer_is_recorded_blocks_a_second_attempt_and_is_never_retried(): void
    {
        $orderId = $this->order();
        $failed = $this->capture('shipment.creation_failed');
        $this->gateway->answerCreate(ShipmentOutcome::unknown('p410', 400, [], ['status' => 400, 'parcel_ids' => ['1234567890'], 'error_code' => 'p410']));

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::UNKNOWN, $result->kind);
        $this->assertSame('unknown_outcome', $result->code);
        $this->assertSame('unknown', $this->shipmentRow($orderId)->state);
        $this->assertNull($this->trackingOf($orderId), 'a parcel_ids hint never writes a number');
        $this->assertSame('unknown', $failed[0][1]);
        $this->assertCount(1, $this->gateway->creates);

        $second = $this->create($orderId);
        $this->assertTrue($second->isRefused());
        $this->assertSame(ShipmentResult::REFUSAL_ALREADY_LIVE, $second->code, 'an unknown shipment is live: the unique live_key forbids a newer attempt');
        $this->assertCount(1, $this->gateway->creates, 'no second call');
    }

    public function test_a_gateway_that_throws_is_unknown_never_retried(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(new \RuntimeException('boom with a secret'));

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::UNKNOWN, $result->kind);
        $this->assertSame('unknown', $this->shipmentRow($orderId)->state);
        $this->assertStringNotContainsString('secret', (string) $this->shipmentRow($orderId)->response_snapshot);
    }

    public function test_a_different_number_of_parcels_than_asked_is_unknown(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created(['1111111111', '2222222222']));

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::UNKNOWN, $result->kind);
        $this->assertSame('unknown', $this->shipmentRow($orderId)->state);
        $this->assertNull($this->trackingOf($orderId));
    }

    // ---- create: refusals before anything is attempted -------------------------------------------------------------------------------------

    public function test_a_second_click_is_refused_as_already_live_without_a_call(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->create($orderId);

        $second = $this->create($orderId);

        $this->assertSame(ShipmentResult::REFUSED, $second->kind);
        $this->assertSame('already_live', $second->code);
        $this->assertSame('created', $second->shipment->state()->value);
        $this->assertCount(1, $this->gateway->creates);
        $this->assertSame(1, DB::table('shipments')->where('order_id', $orderId)->count());
    }

    public function test_the_database_guard_is_a_typed_refusal_not_an_exception(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->create($orderId);
        $real = app(ShipmentRepository::class);

        // The pre-check sees nothing (a race: the other click committed after it); only the unique live_key stops the second insert.
        $blind = new class($real) implements ShipmentRepository
        {
            public int $liveReads = 0;

            public function __construct(private ShipmentRepository $real) {}

            public function save(Shipment $shipment): void
            {
                $this->real->save($shipment);
            }

            public function findById(string $id): ?Shipment
            {
                return $this->real->findById($id);
            }

            public function findLiveByOrderId(string $orderId): ?Shipment
            {
                return $this->liveReads++ < 2 ? null : $this->real->findLiveByOrderId($orderId);
            }

            public function findByOrderId(string $orderId): array
            {
                return $this->real->findByOrderId($orderId);
            }

            public function nextAttemptFor(string $orderId): int
            {
                return $this->real->nextAttemptFor($orderId);
            }
        };
        $this->app->instance(ShipmentRepository::class, $blind);

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::REFUSED, $result->kind);
        $this->assertSame('already_live', $result->code);
        $this->assertCount(1, $this->gateway->creates);
        $this->assertSame(1, DB::table('shipments')->where('order_id', $orderId)->count());
    }

    /** @param array<string, mixed> $order */
    #[DataProvider('refusals')]
    public function test_a_refusal_writes_no_row_and_calls_nothing(array $order, string $reason): void
    {
        $orderId = $this->order($order);

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::REFUSED, $result->kind);
        $this->assertSame($reason, $result->code);
        $this->assertSame(0, DB::table('shipments')->count());
        $this->assertSame([], $this->gateway->creates);
        $this->assertNull($this->trackingOf($orderId));
    }

    public static function refusals(): array
    {
        return [
            'not confirmed' => [['status' => OrderStatus::PLACED], 'order_not_confirmed'],
            'already shipped' => [['status' => OrderStatus::SHIPPED], 'order_not_confirmed'],
            // VAL-2a: a direct call is refused for every status that is not `confirmed`, whatever the page showed (nothing written, no carrier call)
            'cancelled' => [['status' => OrderStatus::CANCELLED], 'order_not_confirmed'],
            'refunded' => [['status' => OrderStatus::REFUNDED], 'order_not_confirmed'],
            'delivered' => [['status' => OrderStatus::DELIVERED], 'order_not_confirmed'],
            'bank transfer not paid' => [['method' => 'bank_transfer'], 'bank_transfer_unpaid'],
            'no locker row' => [['locker' => false], 'not_a_locker_order'],
        ];
    }

    public function test_a_settled_bank_transfer_order_may_get_a_voucher(): void
    {
        $orderId = $this->order(['method' => null]);
        $this->payment($orderId, 'bank_transfer', 2550, settle: true);
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $this->assertSame(ShipmentResult::CREATED, $this->create($orderId)->kind);
    }

    public function test_two_pending_cod_payments_or_a_settled_one_is_cod_state_unclear(): void
    {
        $two = $this->order();
        $this->payment($two, 'cash_on_delivery', 100);
        $this->assertSame('cod_state_unclear', $this->create($two)->code);

        $settled = $this->order(['method' => null]);
        $this->payment($settled, 'cash_on_delivery', 2550, settle: true);
        $this->assertSame('cod_state_unclear', $this->create($settled)->code);

        $this->assertSame(0, DB::table('shipments')->count());
    }

    public function test_a_voided_cod_payment_is_history_and_the_pending_one_gives_the_amount(): void
    {
        $orderId = $this->order(['method' => null]);
        $old = $this->payment($orderId, 'cash_on_delivery', 2550);
        $old->void(new DateTimeImmutable);
        app(PaymentRepository::class)->save($old);
        $this->payment($orderId, 'cash_on_delivery', 3100);
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $this->assertSame(ShipmentResult::CREATED, $this->create($orderId)->kind);
        $this->assertSame(3100, $this->gateway->creates[0]->cashOnDeliveryMinor);
    }

    public function test_only_voided_cod_payments_is_cod_state_unclear_never_prepaid(): void
    {
        $orderId = $this->order(['method' => null]);
        $voided = $this->payment($orderId, 'cash_on_delivery', 2550);
        $voided->void(new DateTimeImmutable);
        app(PaymentRepository::class)->save($voided);

        $result = $this->create($orderId);

        $this->assertSame(ShipmentResult::REFUSED, $result->kind);
        $this->assertSame('cod_state_unclear', $result->code);
        $this->assertSame([], $this->gateway->creates);
        $this->assertSame(0, DB::table('shipments')->count());
    }

    public function test_after_an_order_edit_voids_and_reissues_the_payment_the_voucher_collects_the_new_amount(): void
    {
        // The SAME mechanism OrderEditor::apply() uses for the payment (PendingPaymentReissuer, step 9 of its docblock): void the pending payment and
        // issue a new pending one for the new total. A full OrderEditor run needs a checkout-placed order with its sale-line snapshots: not cheap.
        $orderId = $this->order();
        $pending = app(PaymentRepository::class)->findByOrderId($orderId)[0];
        DB::transaction(fn () => app(\App\Services\PendingPaymentReissuer::class)->reissueFor($pending, Money::fromMinorUnits(3300, 'EUR'), new DateTimeImmutable));
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $cod = array_filter(app(PaymentRepository::class)->findByOrderId($orderId), static fn ($p): bool => $p->method() === 'cash_on_delivery');
        $this->assertCount(2, $cod, 'one voided, one pending');
        $this->assertSame(ShipmentResult::CREATED, $this->create($orderId)->kind);
        $this->assertSame(3300, $this->gateway->creates[0]->cashOnDeliveryMinor);
    }

    public function test_the_cod_amount_is_the_pending_payment_not_the_order_total(): void
    {
        $orderId = $this->order(['cod' => 2000]);
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $this->create($orderId);

        $this->assertSame(2000, $this->gateway->creates[0]->cashOnDeliveryMinor);
    }

    public function test_a_courier_that_is_off_or_has_no_gateway_is_not_ready(): void
    {
        $orderId = $this->order();
        app(SiteSettingsRepository::class)->forget('couriers.boxnow.enabled');

        $this->assertSame('courier_not_ready', $this->create($orderId)->code);

        $this->enableBoxNow();
        $this->assertSame('courier_not_ready', $this->service()->create($orderId, 'nosuch', '2')->code);
        $this->assertSame(0, DB::table('shipments')->count());
    }

    #[DataProvider('badSizes')]
    public function test_a_bad_size_is_refused(string $size): void
    {
        $orderId = $this->order();

        $this->assertSame('bad_size', $this->create($orderId, $size)->code);
        $this->assertSame(0, DB::table('shipments')->count());
    }

    public static function badSizes(): array
    {
        return [[''], ['0'], ['x'], ['-1'], ['100']];
    }

    public function test_a_fixed_line_or_unreadable_phone_is_refused_before_a_row(): void
    {
        foreach (['+35929876543', 'not a phone'] as $phone) {
            $orderId = $this->order();
            DB::table('orders')->where('id', $orderId)->update(['phone' => $phone]);

            $this->assertSame('phone_invalid', $this->create($orderId)->code, $phone);
        }

        $this->assertSame(0, DB::table('shipments')->count());
    }

    public function test_an_unknown_order_is_a_refusal(): void
    {
        $this->assertSame('order_not_found', $this->create('999999')->code);
    }

    // ---- create: hooks after commit ----------------------------------------------------------------------------------------------------------

    public function test_the_hooks_wait_for_the_outer_commit_and_are_dropped_on_a_rollback(): void
    {
        $first = $this->order();
        $second = $this->order();
        $created = $this->capture('shipment.created');
        $this->gateway->answerCreate(FakeVoucherGateway::created(['1111111111']))->answerCreate(FakeVoucherGateway::created(['2222222222'], 'REQ-2'));

        DB::beginTransaction();
        $this->create($first);
        $this->assertCount(0, $created, 'nothing while the outer transaction is open');
        DB::rollBack();
        $this->assertCount(0, $created);

        DB::beginTransaction();
        $this->create($second);
        DB::commit();
        $this->assertCount(1, $created);
    }

    public function test_the_hook_payload_holds_ids_and_codes_and_no_personal_data(): void
    {
        $orderId = $this->order();
        $created = $this->capture('shipment.created');
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $this->create($orderId);

        [$snapshot, $source, $context] = $created[0];
        $payload = (string) json_encode([$snapshot, $context]);

        $this->assertSame('click', $source);
        $this->assertSame($orderId, $snapshot->orderId);
        $this->assertSame('1234567890', $snapshot->trackingNumber);
        $this->assertSame(1, $snapshot->parcelCount);
        $this->assertStringStartsWith('shpe:', $context->eventKey);
        $this->assertSame((string) $this->actorId, $context->staffId);

        foreach (['Ivan', 'Ivanov', '+359', 'buyer@', 'Test street'] as $personal) {
            $this->assertStringNotContainsString($personal, $payload, $personal);
        }
    }

    public function test_a_throwing_listener_leaves_the_voucher_in_place(): void
    {
        $orderId = $this->order();
        Hook::action('shipment.created', function (): void {
            throw new \RuntimeException('a module failed');
        });
        $this->gateway->answerCreate(FakeVoucherGateway::created());

        $this->assertSame(ShipmentResult::CREATED, $this->create($orderId)->kind);
        $this->assertSame('created', $this->shipmentRow($orderId)->state);
    }

    // ---- resolve an unknown ---------------------------------------------------------------------------------------------------------------------

    private function unknownShipment(): array
    {
        $orderId = $this->order();
        $this->setPrefix('TEST');
        $this->gateway->answerCreate(ShipmentOutcome::unknown('timeout'));
        $this->create($orderId);

        return [$orderId, (string) $this->shipmentRow($orderId)->id];
    }

    public function test_a_lookup_that_finds_the_parcel_resolves_the_shipment_as_created(): void
    {
        [$orderId, $id] = $this->unknownShipment();
        $created = $this->capture('shipment.created');
        $this->gateway->answerFind(ShipmentOutcome::ok(200, null, ['1234567890'], null, [], ['status' => 200, 'parcels' => [['id' => '1234567890']]]));

        $result = $this->service()->resolveUnknown($id, $this->actorId);

        $this->assertSame(ShipmentResult::CREATED, $result->kind);
        $row = DB::table('shipments')->where('id', $id)->first();
        $this->assertSame('created', $row->state);
        $this->assertSame('1234567890', $row->external_id);
        $this->assertSame('1234567890', $row->tracking_number);
        $this->assertNull($row->error_code, 'the old unknown code is cleared');
        $this->assertSame('1234567890', $this->trackingOf($orderId));
        $this->assertSame(['unknown', 'resolved_created'], $this->eventNames($id));
        $this->assertCount(1, $created);
        $this->assertSame('resolved', $created[0][1]);
        $this->assertCount(1, $this->gateway->finds, 'exactly ONE lookup');
    }

    public function test_a_lookup_that_finds_nothing_leaves_everything_as_it_was(): void
    {
        [$orderId, $id] = $this->unknownShipment();
        $events = $this->eventNames($id);
        $created = $this->capture('shipment.created');
        $this->gateway->answerFind(ShipmentOutcome::ok(200, null, [], null, [], ['status' => 200]));

        $result = $this->service()->resolveUnknown($id);

        $this->assertSame(ShipmentResult::STILL_UNKNOWN, $result->kind);
        $this->assertSame('not_found', $result->code);
        $this->assertSame('unknown', DB::table('shipments')->where('id', $id)->value('state'), 'never failed automatically');
        $this->assertSame($events, $this->eventNames($id));
        $this->assertNull($this->trackingOf($orderId));
        $this->assertCount(0, $created);
    }

    #[DataProvider('lookupErrors')]
    public function test_a_failed_lookup_leaves_the_shipment_unknown(ShipmentOutcome $answer, string $code): void
    {
        [, $id] = $this->unknownShipment();
        $this->gateway->answerFind($answer);

        $result = $this->service()->resolveUnknown($id);

        $this->assertSame(ShipmentResult::STILL_UNKNOWN, $result->kind);
        $this->assertSame($code, $result->code);
        $this->assertSame('unknown', DB::table('shipments')->where('id', $id)->value('state'));
    }

    public static function lookupErrors(): array
    {
        return [
            'courier down' => [ShipmentOutcome::failed('courier_unavailable'), 'courier_unavailable'],
            'timeout' => [ShipmentOutcome::unknown('timeout'), 'unknown_outcome'],
            'auth' => [ShipmentOutcome::failed('auth_failed'), 'auth_failed'],
            'parcel count differs' => [ShipmentOutcome::ok(200, null, ['1', '2']), 'parcel_count_mismatch'],
        ];
    }

    public function test_the_lookup_uses_the_prefix_stored_with_the_shipment_not_the_current_setting(): void
    {
        [, $id] = $this->unknownShipment();
        $this->setPrefix('OTHER');
        $this->gateway->answerFind(ShipmentOutcome::ok(200, null, []));

        $this->service()->resolveUnknown($id);

        $this->assertSame('TEST', $this->gateway->finds[0]['prefix']);
        $this->assertStringEndsWith('-1', $this->gateway->finds[0]['reference']);
    }

    public function test_a_p410_hint_is_never_a_result(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(ShipmentOutcome::unknown('p410', 400, [], ['status' => 400, 'parcel_ids' => ['1234567890'], 'error_code' => 'p410']));
        $this->create($orderId);
        $id = (string) $this->shipmentRow($orderId)->id;
        $this->gateway->answerFind(ShipmentOutcome::ok(200, null, []));

        $result = $this->service()->resolveUnknown($id);

        $this->assertSame(ShipmentResult::STILL_UNKNOWN, $result->kind);
        $this->assertSame('unknown', DB::table('shipments')->where('id', $id)->value('state'));
        $this->assertSame(['1234567890'], json_decode((string) DB::table('shipments')->where('id', $id)->value('response_snapshot'), true)['parcel_ids'], 'the hint stays for staff');
    }

    public function test_only_an_unknown_shipment_can_be_looked_up(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->create($orderId);

        $this->assertSame('not_unknown', $this->service()->resolveUnknown((string) $this->shipmentRow($orderId)->id)->code);
        $this->assertSame('shipment_not_found', $this->service()->resolveUnknown('01NOSUCH')->code);
        $this->assertSame([], $this->gateway->finds);
    }

    // ---- a shipment stuck in `requesting` ---------------------------------------------------------------------------------------------------

    private function requestingShipment(string $orderId): string
    {
        $spec = new ShipmentSpec(
            destinationKind: DestinationKind::LOCKER,
            currency: 'EUR',
            parcels: [new ShipmentParcelSpec(1000, 2)],
            destinationRef: '5365',
            requestSnapshot: ['courier' => 'boxnow', 'order_number_prefix' => 'TEST', 'order_number' => 'TEST'.$orderId.'-1'],
        );
        $shipment = Shipment::request($orderId, 1, 'boxnow', $spec, 7, new DateTimeImmutable);
        app(ShipmentRepository::class)->save($shipment);

        return (string) $shipment->id();
    }

    public function test_a_young_requesting_shipment_is_refused_and_nothing_is_called(): void
    {
        $id = $this->requestingShipment($this->order());
        $this->travel(ShipmentService::REQUESTING_STALE_AFTER_SECONDS - 30)->seconds();

        $result = $this->service()->resolveUnknown($id);

        $this->assertSame(ShipmentResult::REFUSED, $result->kind);
        $this->assertSame('still_requesting', $result->code);
        $this->assertSame([], $this->gateway->finds);
        $this->assertSame('requesting', DB::table('shipments')->where('id', $id)->value('state'));
    }

    public function test_a_stale_requesting_shipment_is_moved_to_unknown_and_resolved_when_the_lookup_finds_it(): void
    {
        $orderId = $this->order();
        $id = $this->requestingShipment($orderId);
        $failed = $this->capture('shipment.creation_failed');
        $created = $this->capture('shipment.created');
        $this->travel(ShipmentService::REQUESTING_STALE_AFTER_SECONDS + 1)->seconds();
        $this->gateway->answerFind(ShipmentOutcome::ok(200, null, ['1234567890'], null, [], ['status' => 200, 'parcels' => [['id' => '1234567890']]]));

        $result = $this->service()->resolveUnknown($id, $this->actorId);

        $this->assertSame(ShipmentResult::CREATED, $result->kind);
        $row = DB::table('shipments')->where('id', $id)->first();
        $this->assertSame('created', $row->state);
        $this->assertSame('1234567890', $this->trackingOf($orderId));
        $this->assertSame(['unknown', 'resolved_created'], $this->eventNames($id));
        $this->assertSame(['staff', 'staff'], DB::table('shipment_events')->where('shipment_id', $id)->orderBy('id')->pluck('source')->all());
        $this->assertCount(1, $this->gateway->finds, 'exactly one lookup');
        $this->assertSame('TEST', $this->gateway->finds[0]['prefix']);
        $this->assertCount(1, $failed, 'the move to unknown is announced once');
        $this->assertSame('unknown', $failed[0][1]);
        $this->assertCount(1, $created);
    }

    public function test_a_stale_requesting_shipment_the_lookup_does_not_find_ends_unknown_with_the_note(): void
    {
        $id = $this->requestingShipment($this->order());
        $this->travel(ShipmentService::REQUESTING_STALE_AFTER_SECONDS + 1)->seconds();
        $this->gateway->answerFind(ShipmentOutcome::ok(200, null, []));

        $result = $this->service()->resolveUnknown($id);

        $this->assertSame(ShipmentResult::STILL_UNKNOWN, $result->kind);
        $row = DB::table('shipments')->where('id', $id)->first();
        $this->assertSame('unknown', $row->state, 'never failed automatically');
        $this->assertSame('unknown_outcome', $row->error_code);
        $this->assertSame('stale_requesting', json_decode((string) $row->response_snapshot, true)['note']);
        $this->assertSame(['unknown'], $this->eventNames($id));
    }

    public function test_a_stale_requesting_shipment_with_no_courier_ready_is_not_moved(): void
    {
        $id = $this->requestingShipment($this->order());
        $this->travel(ShipmentService::REQUESTING_STALE_AFTER_SECONDS + 1)->seconds();
        app(SiteSettingsRepository::class)->forget('couriers.boxnow.enabled');

        $this->assertSame('courier_not_ready', $this->service()->resolveUnknown($id)->code);
        $this->assertSame('requesting', DB::table('shipments')->where('id', $id)->value('state'));
    }

    // ---- cancel -------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_cancel_of_every_parcel_makes_the_shipment_cancelled_and_leaves_the_order_alone(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->create($orderId);
        $id = (string) $this->shipmentRow($orderId)->id;
        $cancelled = $this->capture('shipment.cancelled');
        $tracking = $this->capture('order.tracking_recorded');
        $this->gateway->answerCancel(ShipmentOutcome::ok(200, null, ['1234567890']));

        $result = $this->service()->cancel($id, $this->actorId);

        $this->assertSame(ShipmentResult::CANCELLED, $result->kind);
        $this->assertSame(['1234567890'], $this->gateway->cancels);
        $row = DB::table('shipments')->where('id', $id)->first();
        $this->assertSame('cancelled', $row->state);
        $this->assertSame($this->actorId, (int) $row->cancelled_by);
        $this->assertSame(['created', 'cancel_requested', 'cancelled'], $this->eventNames($id));
        $this->assertCount(1, $cancelled);
        $this->assertSame('cancelled', $cancelled[0][0]->state);
        $this->assertNull($this->trackingOf($orderId), 'COUR-3a.6: a cancel that ends in cancelled clears the number of the order');
        $this->assertCount(1, $tracking, 'and fires order.tracking_recorded once');
        $this->assertSame('shipment_cancelled', $tracking[0][4]);
        $this->assertSame('confirmed', $this->statusOf($orderId));
    }

    public function test_a_repeat_on_a_cancelled_shipment_is_a_no_op(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->create($orderId);
        $id = (string) $this->shipmentRow($orderId)->id;
        $this->gateway->answerCancel(ShipmentOutcome::ok(200, null, ['1234567890']));
        $this->service()->cancel($id);
        $events = $this->eventNames($id);

        $again = $this->service()->cancel($id);

        $this->assertSame(ShipmentResult::ALREADY_CANCELLED, $again->kind);
        $this->assertSame(['1234567890'], $this->gateway->cancels, 'the courier was not asked again');
        $this->assertSame($events, $this->eventNames($id));
    }

    public function test_a_refused_cancel_changes_nothing_and_returns_the_closed_code(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->create($orderId);
        $id = (string) $this->shipmentRow($orderId)->id;
        $cancelled = $this->capture('shipment.cancelled');
        $this->gateway->answerCancel(ShipmentOutcome::failed('cannot_cancel', 'p420', 400));

        $result = $this->service()->cancel($id);

        $this->assertSame(ShipmentResult::CANCEL_REFUSED, $result->kind);
        $this->assertSame('cannot_cancel', $result->code);
        $this->assertSame('created', DB::table('shipments')->where('id', $id)->value('state'));
        $this->assertSame(['created'], $this->eventNames($id));
        $this->assertCount(0, $cancelled);
    }

    public function test_a_lost_answer_leaves_cancel_requested_and_asking_again_finishes_it(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->create($orderId);
        $id = (string) $this->shipmentRow($orderId)->id;
        $cancelled = $this->capture('shipment.cancelled');
        $this->gateway->answerCancel(ShipmentOutcome::unknown('timeout'))->answerCancel(ShipmentOutcome::ok(200, null, ['1234567890']));

        $first = $this->service()->cancel($id);

        $this->assertSame(ShipmentResult::CANCEL_PENDING, $first->kind);
        $this->assertSame('cancel_requested', DB::table('shipments')->where('id', $id)->value('state'));
        $this->assertCount(0, $cancelled, 'no fact yet');

        $second = $this->service()->cancel($id);

        $this->assertSame(ShipmentResult::CANCELLED, $second->kind);
        $this->assertSame('cancelled', DB::table('shipments')->where('id', $id)->value('state'));
        $this->assertSame(['created', 'cancel_requested', 'cancelled'], $this->eventNames($id));
        $this->assertCount(1, $cancelled);
    }

    public function test_a_partial_cancel_stays_cancel_requested(): void
    {
        $orderId = $this->order();
        $shipment = $this->createdShipment($orderId, ['1111111111', '2222222222']);
        $id = (string) $shipment->id();
        $this->gateway->answerCancel(ShipmentOutcome::ok(200, null, ['1111111111']))->answerCancel(ShipmentOutcome::failed('cannot_cancel', 'p420', 400))
            ->answerCancel(ShipmentOutcome::ok(200, null, ['1111111111']))->answerCancel(ShipmentOutcome::ok(200, null, ['2222222222']));

        $partial = $this->service()->cancel($id);

        $this->assertSame(ShipmentResult::CANCEL_PENDING, $partial->kind);
        $this->assertSame('cannot_cancel', $partial->code);
        $this->assertSame('cancel_requested', DB::table('shipments')->where('id', $id)->value('state'));

        $this->assertSame(ShipmentResult::CANCELLED, $this->service()->cancel($id)->kind);
        $this->assertSame(['1111111111', '2222222222', '1111111111', '2222222222'], $this->gateway->cancels);
    }

    public function test_only_a_created_or_cancel_requested_shipment_can_be_cancelled(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(ShipmentOutcome::failed('rejected'));
        $this->create($orderId);

        $this->assertSame('not_cancellable', $this->service()->cancel((string) $this->shipmentRow($orderId)->id)->code);
        $this->assertSame('shipment_not_found', $this->service()->cancel('01NOSUCH')->code);
        $this->assertSame([], $this->gateway->cancels);
    }

    // ---- label ------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_label_is_fetched_for_the_whole_request_with_the_stored_prefix_and_nothing_is_stored(): void
    {
        $orderId = $this->order();
        $this->setPrefix('TEST');
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->create($orderId);
        $id = (string) $this->shipmentRow($orderId)->id;
        $this->setPrefix('CHANGED');
        $this->gateway->answerLabel(FakeVoucherGateway::pdf());

        $result = $this->service()->label($id, 'pdf');

        $this->assertSame(ShipmentResult::LABEL, $result->kind);
        $this->assertStringStartsWith('%PDF', $result->label->pdf);
        $this->assertSame(['reference' => $orderId.'-1', 'format' => 'pdf', 'prefix' => 'TEST'], $this->gateway->labels[0]);
        $this->assertNull(DB::table('shipments')->where('id', $id)->value('label_path'));
        $this->assertSame(['created'], $this->eventNames($id), 'no label_stored row');
    }

    public function test_a_label_that_is_not_ready_is_label_unavailable_and_leaves_the_shipment_created(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->create($orderId);
        $id = (string) $this->shipmentRow($orderId)->id;
        $this->gateway->answerLabel(ShipmentOutcome::failed('label_unavailable', 'http_404', 404));

        $result = $this->service()->label($id);

        $this->assertSame(ShipmentResult::LABEL_UNAVAILABLE, $result->kind);
        $this->assertSame('label_unavailable', $result->code);
        $this->assertSame('created', DB::table('shipments')->where('id', $id)->value('state'));
    }

    public function test_a_label_needs_a_created_shipment(): void
    {
        $orderId = $this->order();
        $this->gateway->answerCreate(ShipmentOutcome::unknown('timeout'));
        $this->create($orderId);

        $this->assertSame('not_created', $this->service()->label((string) $this->shipmentRow($orderId)->id)->code);
        $this->assertSame('shipment_not_found', $this->service()->label('01NOSUCH')->code);
        $this->assertSame([], $this->gateway->labels);
    }

    public function test_the_state_enum_still_calls_unknown_live(): void
    {
        $this->assertTrue(ShipmentState::UNKNOWN->isLive(), 'the live_key guard treats unknown as live');
    }

    // ---- PAY-2: an online payment, and nothing is "prepaid" until the money is in --------------------------------------------

    public function test_an_unpaid_online_order_gets_no_voucher(): void
    {
        FakeOnlinePayment::install($this->app);

        foreach ([FakeOnlinePayment::CODE, 'mystery_pay'] as $method) {
            $orderId = $this->order(['method' => $method]);
            $result = $this->create($orderId);

            $this->assertSame(ShipmentResult::REFUSED, $result->kind);
            $this->assertSame('online_payment_unpaid', $result->code);
            $this->assertNull($this->shipmentRow($orderId));
        }

        $this->assertSame([], $this->gateway->creates);
    }

    public function test_a_captured_online_order_gets_a_voucher_with_nothing_to_collect(): void
    {
        FakeOnlinePayment::install($this->app);
        $orderId = $this->order(['method' => null]);
        $payment = Payment::create($orderId, FakeOnlinePayment::CODE, Money::fromMinorUnits(2550, 'EUR'), PaymentStatus::PENDING);
        CapturedPayment::capture($payment, 'ref-1', new DateTimeImmutable('2026-09-28 09:00:00'));
        app(PaymentRepository::class)->save($payment);

        $this->assertNull(app(CollectOnDelivery::class)->minor($orderId));
        $this->gateway->answerCreate(FakeVoucherGateway::created());
        $this->assertSame(ShipmentResult::CREATED, $this->create($orderId)->kind);
    }

    public static function notPaidUpFront(): array
    {
        return ['online' => [FakeOnlinePayment::CODE], 'unknown' => ['mystery_pay'], 'bank transfer' => ['bank_transfer']];
    }

    #[DataProvider('notPaidUpFront')]
    public function test_an_unpaid_order_that_is_not_cash_on_delivery_is_never_prepaid(string $method): void
    {
        FakeOnlinePayment::install($this->app);
        $orderId = $this->order(['method' => $method]);

        $this->expectException(ShipmentRefusedException::class);
        app(CollectOnDelivery::class)->minor($orderId);
    }

    public function test_the_block_says_the_order_is_not_paid_yet(): void
    {
        app(SiteSettingsRepository::class)->set('couriers.boxnow.waybills', 'one_click');
        $orderId = $this->order(['method' => 'bank_transfer']);
        $block = app(VoucherBlock::class)->forOrder($orderId, 'boxnow', 'confirmed');

        $this->assertSame('unpaid', $block['collect']['kind']);
        $this->assertFalse($block['showForm'], 'no create form for an unpaid order');
        // the line lives inside the create form, so for an unpaid order it reaches only what reads the block's data
        foreach (['en', 'bg'] as $locale) {
            $this->assertNotSame('shipments.block.collect_unpaid', __('shipments.block.collect_unpaid', [], $locale));
        }
    }
}
