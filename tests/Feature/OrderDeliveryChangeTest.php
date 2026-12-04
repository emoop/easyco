<?php

namespace Tests\Feature;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Services\CheckoutInput;
use App\Services\CheckoutOrchestrator;
use App\Services\DeliveryChange\DeliveryChangeRefusedException;
use App\Services\DeliveryChange\DeliveryChangeRequest;
use App\Services\DeliveryChange\DeliveryChangeSummary;
use App\Services\DeliveryChange\OrderDeliveryChanger;
use App\Services\Exceptions\StaleOrderEditException;
use App\Services\MethodQuote;
use App\Services\OrderCurrentLinesResolver;
use App\Services\QuoteDestination;
use App\Services\ShippingQuoteService;
use App\Support\BgPostcodes;
use DateTimeImmutable;
use EasyCo\Address\Enums\AddressDeliveryType;
use EasyCo\Cart\Cart;
use EasyCo\Cart\CartLineAdder;
use EasyCo\Cart\Contracts\CartRepository;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Product;
use EasyCo\Extensibility\Hook;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\StockLevel;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Order;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Contracts\PaymentMethodAdapter;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Payment\PaymentAttemptResult;
use EasyCo\Payment\PaymentContext;
use EasyCo\Payment\PaymentRefundAttemptResult;
use EasyCo\Pricing\Contracts\PriceListItemRepository;
use EasyCo\Pricing\Contracts\PriceListRepository;
use EasyCo\Pricing\Enums\PriceListItemTargetType;
use EasyCo\Pricing\Enums\PriceListMode;
use EasyCo\Pricing\Money;
use EasyCo\Pricing\Price;
use EasyCo\Pricing\PriceList;
use EasyCo\Pricing\PriceListItem;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipments\ShipmentParcelSpec;
use EasyCo\Shipments\ShipmentSpec;
use EasyCo\Shipping\Contracts\ShippingMethodRepository;
use EasyCo\Shipping\Enums\ShippingDeliveryType;
use EasyCo\Shipping\Enums\ShippingMethodKind;
use EasyCo\Shipping\ShippingMethod;
use Filament\Actions\Testing\TestAction;
use InvalidArgumentException;
use RuntimeException;
use Filament\Notifications\Livewire\Notifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsShippingZones;
use Tests\Concerns\EnablesBoxNow;
use Tests\TestCase;

/**
 * COUR-2c stage 3 (order-delivery-edit-design.md §A-§E): «Change delivery» with the computed price, for orders whose payment is not settled.
 *
 * Fixture: one product 10.00 x2 (goods 20.00), cash on delivery, a Bulgarian zone with two address methods (A 5.00, B 8.00) and a BOX NOW
 * locker method (3.00) with two lockers in Sofia.
 */
class OrderDeliveryChangeTest extends TestCase
{
    use BuildsShippingZones;
    use EnablesBoxNow;
    use RefreshDatabase;

    private string $zoneId;

    private string $courierA;

    private string $courierB;

    private string $lockerMethod;

    /** @var list<int> */
    private array $lockers = [];

    private string $variationId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableBoxNow();
        $this->zoneId = (string) $this->zone('Bulgaria', 0)->id();
        $this->courierA = (string) $this->method($this->zoneId, 'Courier A', 500)->id();
        $this->courierB = (string) $this->method($this->zoneId, 'Courier B', 800)->id();

        $locker = ShippingMethod::create($this->zoneId, 'Locker', ShippingMethodKind::FLAT, 0, true, 300, [], null, 'boxnow', true, courier: 'boxnow', deliveryType: ShippingDeliveryType::LOCKER);
        app(ShippingMethodRepository::class)->save($locker);
        $this->lockerMethod = (string) $locker->id();

        $this->lockers = [$this->locker('5365', 'Locker One'), $this->locker('5366', 'Locker Two')];

        $product = Product::createSimple('Alpha Widget', 'SKU-ALPHA', 'alpha-widget');
        app(ProductRepository::class)->save($product);
        $this->variationId = $product->variations()[0]->id();

        $list = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
        app(PriceListRepository::class)->save($list);
        app(PriceListItemRepository::class)->save(new PriceListItem(null, $list->id(), PriceListItemTargetType::VARIATION, $this->variationId, Price::exclusiveOfTax(Money::fromDecimal('10.00', 'EUR'), 0)));
        app(StockLevelRepository::class)->save(StockLevel::forVariation($this->variationId, 50));
    }

    private function locker(string $ref, string $name, string $carrier = 'boxnow', string $kind = 'locker', array $with = []): int
    {
        return (int) DB::table('shipping_pickup_points')->insertGetId($with + [
            'carrier_code' => $carrier, 'external_ref' => $ref, 'kind' => $kind, 'name' => $name,
            'settlement_name' => 'Sofia', 'address_line' => $name.' street 1', 'is_active' => 1,
        ]);
    }

    private function place(string $paymentMethod = 'cash_on_delivery'): Order
    {
        $cart = Cart::forGuest((string) Str::uuid(), new DateTimeImmutable('+10 days'));
        app(CartLineAdder::class)->addLine($cart, $this->variationId, 2, null, null);

        return app(CheckoutOrchestrator::class)->place(new CheckoutInput(
            cartId: $cart->id(),
            email: 'guest@example.com',
            recipientFirstName: 'Guest', recipientLastName: 'Buyer',
            phone: '+359888000000',
            paymentMethod: $paymentMethod,
            accountId: null,
            guestCartToken: app(CartRepository::class)->findById($cart->id())?->sessionToken(),
            addressId: null,
            deliveryType: AddressDeliveryType::STREET_ADDRESS,
            country: 'BG',
            city: 'Sofia',
            addressLine1: 'Vitosha Blvd 1',
            shippingMethodId: $this->courierA, quoteHandle: 'qh_'.str_repeat('a', 40), expectedShippingMinor: 500,
        ), new DateTimeImmutable('2026-09-29 12:00:00'))->order();
    }

    private function fresh(string $orderId): Order
    {
        return app(OrderRepository::class)->findById($orderId);
    }

    private function street(array $with = []): DeliveryChangeRequest
    {
        return new DeliveryChangeRequest(...($with + [
            'kind' => 'address', 'recipientFirstName' => 'Guest', 'recipientLastName' => 'Buyer', 'phone' => '+359888000000',
            'country' => 'BG', 'settlement' => 'Sofia', 'addressLine1' => 'Vitosha Blvd 1', 'methodId' => $this->courierA,
        ]));
    }

    private function toLocker(array $with = []): DeliveryChangeRequest
    {
        return new DeliveryChangeRequest(...($with + [
            'kind' => 'locker', 'recipientFirstName' => 'Guest', 'recipientLastName' => 'Buyer', 'phone' => '+359888000000',
            'country' => 'BG', 'settlement' => 'Sofia', 'methodId' => $this->lockerMethod, 'pointId' => (string) $this->lockers[0],
        ]));
    }

    private function change(string $orderId, DeliveryChangeRequest $request, int $expectedShippingMinor, ?int $revision = null): void
    {
        app(OrderDeliveryChanger::class)->change($orderId, $revision ?? $this->fresh($orderId)->editRevision(), $expectedShippingMinor, $request, new DateTimeImmutable);
    }

    /** Refused with this code, and the order, its payments, point row and history exactly as before. */
    private function assertRefused(string $code, string $orderId, DeliveryChangeRequest $request, int $expectedShippingMinor, ?int $revision = null): void
    {
        $before = $this->snapshot($orderId);

        try {
            $this->change($orderId, $request, $expectedShippingMinor, $revision);
            $this->fail("expected the refusal \"{$code}\"");
        } catch (DeliveryChangeRefusedException $e) {
            $this->assertSame($code, $e->reason);
        }

        $this->assertEquals($before, $this->snapshot($orderId), 'a refusal writes nothing');
    }

    private function snapshot(string $orderId): array
    {
        return [
            DB::table('orders')->where('id', $orderId)->get()->all(),
            DB::table('payments')->where('order_id', $orderId)->orderBy('id')->get()->all(),
            DB::table('order_pickup_points')->where('order_id', $orderId)->get()->all(),
            DB::table('order_events')->where('order_id', $orderId)->count(),
        ];
    }

    private function livePayments(string $orderId): array
    {
        return DB::table('payments')->where('order_id', $orderId)->whereNull('voided_at')->pluck('amount_minor')->map(fn ($amount) => (int) $amount)->all();
    }

    private function shipment(string $orderId, string $state): void
    {
        $spec = new ShipmentSpec(
            destinationKind: DestinationKind::LOCKER,
            currency: 'EUR',
            parcels: [new ShipmentParcelSpec(1000, 2)],
            destinationRef: '5365',
            originRef: '2',
            serviceCode: 'locker',
            requestSnapshot: ['courier' => 'boxnow'],
        );
        $shipment = Shipment::request($orderId, 1, 'boxnow', $spec, 7, new DateTimeImmutable);
        app(ShipmentRepository::class)->save($shipment);
        DB::table('shipments')->where('id', $shipment->id())->update(['state' => $state]);
    }

    // ---- the price ----------------------------------------------------------------------------------------------------------------------------

    public function test_offers_for_an_order_equal_the_checkout_quote_for_the_same_goods_and_destination(): void
    {
        $this->shippingClass('bulky', 'Bulky');
        $this->perClassMethod($this->zoneId, 'By class', ['bulky' => 900], base: 400, freeAbove: 100000);
        $this->perClassMethod($this->zoneId, 'Free above', [], base: 600, freeAbove: 1500);
        DB::table('catalog_variations')->where('id', $this->variationId)->update(['shipping_class' => 'bulky']);

        Hook::filter('shipping.quotes', fn (array $methods, array $context): array => array_map(
            static fn (MethodQuote $quote): MethodQuote => $quote->name === 'Courier B'
                ? new MethodQuote($quote->methodId, $quote->name, $quote->kind, $quote->requiresPickupPoint, $quote->currency, 111, $quote->unavailableReason, $quote->serviceCode)
                : $quote,
            $methods,
        ));

        $cart = Cart::forGuest((string) Str::uuid(), new DateTimeImmutable('+10 days'));
        app(CartLineAdder::class)->addLine($cart, $this->variationId, 2, null, null);
        $order = $this->place();
        $destination = QuoteDestination::forAddress(AddressDeliveryType::STREET_ADDRESS, 'BG', 'Sofia', '1000');
        $amounts = static fn (array $methods): array => array_column(array_map(static fn (MethodQuote $quote): array => [$quote->methodId, $quote->amountMinor], $methods), 1, 0);

        $service = app(ShippingQuoteService::class);
        $checkout = $service->quote(app(CartRepository::class)->findById($cart->id()), null, $destination);
        $forOrder = $service->offersForOrder($order, app(OrderCurrentLinesResolver::class)->resolve($order), $destination);
        $filtered = $service->applyQuotesFilter($forOrder, $destination);

        $this->assertSame($amounts($checkout->methods), $amounts($forOrder->methods));
        $this->assertSame($amounts($checkout->methods), $amounts($filtered->methods));
        $this->assertSame(111, $amounts($forOrder->methods)[$this->courierB], 'the shipping.quotes filter applies');
        $this->assertContains(900, $amounts($forOrder->methods), 'the class rate');
        $this->assertContains(0, $amounts($forOrder->methods), 'the free threshold');
    }

    public function test_the_same_method_keeps_the_price_and_a_method_change_recalculates(): void
    {
        $orderId = $this->place()->id();
        DB::table('shipping_methods')->where('id', (int) $this->courierA)->update(['amount_minor' => 999]);

        $this->change($orderId, $this->street(['settlement' => 'Plovdiv']), 500);

        $order = $this->fresh($orderId);
        $this->assertSame('Plovdiv', $order->city());
        $this->assertSame(500, $order->shipping()->minorValue(), 'same method and kind: the stored price stays');
        $this->assertSame(1, $order->editRevision());
        $this->assertSame([2500], $this->livePayments($orderId), 'no money change, no payment change');
        $this->assertCount(1, DB::table('payments')->where('order_id', $orderId)->get());

        $this->change($orderId, $this->street(['settlement' => 'Plovdiv', 'methodId' => $this->courierB]), 800);

        $order = $this->fresh($orderId);
        $this->assertSame(800, $order->shipping()->minorValue());
        $this->assertSame(2800, $order->total()->minorValue());
        $this->assertSame('Courier B', $order->shippingMethodName());
        $this->assertSame($this->courierB, $order->shippingMethodCode());
        $this->assertSame([2800], $this->livePayments($orderId), 'the pending cash on delivery is reissued');
        $this->assertCount(2, DB::table('payments')->where('order_id', $orderId)->get());
    }

    public function test_a_recipient_only_correction_needs_no_offer(): void
    {
        $orderId = $this->place()->id();
        DB::table('shipping_methods')->where('id', (int) $this->courierA)->update(['is_active' => 0]);

        $this->change($orderId, $this->street(['recipientFirstName' => 'Maria', 'phone' => '+359877654321']), 500);

        $order = $this->fresh($orderId);
        $this->assertSame('Maria', $order->recipientFirstName());
        $this->assertSame('+359877654321', $order->phone());
        $this->assertSame(500, $order->shipping()->minorValue());
    }

    public function test_a_pending_bank_transfer_is_reissued_with_the_new_total(): void
    {
        $orderId = $this->place('bank_transfer')->id();

        $this->change($orderId, $this->street(['methodId' => $this->courierB]), 800);

        $this->assertSame([2800], $this->livePayments($orderId));
        $this->assertSame('bank_transfer', DB::table('payments')->where('order_id', $orderId)->whereNull('voided_at')->value('method'));
    }

    public function test_a_never_answered_payment_refuses_a_change_of_the_total_only(): void
    {
        $orderId = $this->place()->id();
        DB::table('payments')->where('order_id', $orderId)->delete();
        app(PaymentRepository::class)->save(Payment::create($orderId, 'cash_on_delivery', Money::fromMinorUnits(2500, 'EUR'), PaymentStatus::PENDING));

        $this->assertRefused('payment_not_answered', $orderId, $this->street(['methodId' => $this->courierB]), 800);

        $this->change($orderId, $this->street(['settlement' => 'Plovdiv']), 500);
        $this->assertSame('Plovdiv', $this->fresh($orderId)->city());
    }

    public function test_a_total_of_zero_only_voids_the_pending_payment(): void
    {
        $orderId = $this->place()->id();
        DB::table('orders')->where('id', $orderId)->update(['discount_minor' => 2000, 'total_minor' => 500]);
        DB::table('payments')->where('order_id', $orderId)->update(['amount_minor' => 500]);
        DB::table('shipping_methods')->where('id', (int) $this->courierB)->update(['amount_minor' => 0]);

        $this->change($orderId, $this->street(['methodId' => $this->courierB]), 0);

        $this->assertSame(0, $this->fresh($orderId)->total()->minorValue());
        $this->assertSame([], $this->livePayments($orderId));
    }

    public function test_a_price_that_changed_between_the_preview_and_the_save_is_refused_with_the_new_price(): void
    {
        $orderId = $this->place()->id();
        DB::table('shipping_methods')->where('id', (int) $this->courierB)->update(['amount_minor' => 850]);
        $before = $this->snapshot($orderId);

        try {
            $this->change($orderId, $this->street(['methodId' => $this->courierB]), 800);
            $this->fail('expected price_changed');
        } catch (DeliveryChangeRefusedException $e) {
            $this->assertSame('price_changed', $e->reason);
            $this->assertSame(850, $e->price->minorValue());
        }

        $this->assertEquals($before, $this->snapshot($orderId));
    }

    // ---- the refusals -------------------------------------------------------------------------------------------------------------------------

    public function test_no_offered_method_is_refused_and_so_is_a_method_not_offered(): void
    {
        $orderId = $this->place()->id();

        $this->assertRefused('no_method', $orderId, $this->street(['country' => 'GR', 'settlement' => 'Athens']), 500);
        $this->assertRefused('method_required', $orderId, $this->street(['methodId' => $this->lockerMethod, 'settlement' => 'Plovdiv']), 300);
    }

    public function test_nothing_changed_and_a_stale_revision_are_refused(): void
    {
        $orderId = $this->place()->id();

        $this->assertRefused('nothing_changed', $orderId, $this->street(), 500);

        $this->change($orderId, $this->street(['settlement' => 'Plovdiv']), 500);

        $this->expectException(StaleOrderEditException::class);
        $this->change($orderId, $this->street(['settlement' => 'Varna']), 500, revision: 0);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function liveVoucherStates(): array
    {
        return [
            'requesting' => ['requesting', 'voucher_unclear'],
            'unknown' => ['unknown', 'voucher_unclear'],
            'created' => ['created', 'voucher_live'],
        ];
    }

    #[DataProvider('liveVoucherStates')]
    public function test_a_live_voucher_refuses(string $state, string $code): void
    {
        $orderId = $this->place()->id();
        $this->shipment($orderId, $state);

        $this->assertRefused($code, $orderId, $this->street(['recipientFirstName' => 'Maria']), 500);
    }

    public function test_a_settled_payment_and_a_shipped_order_refuse(): void
    {
        $settled = $this->place()->id();
        DB::table('payments')->where('order_id', $settled)->update(['status' => PaymentStatus::CAPTURED->value, 'confirmed_at' => now()]);
        $this->assertRefused('settled', $settled, $this->street(['recipientFirstName' => 'Maria']), 500);

        $shipped = $this->place()->id();
        DB::table('orders')->where('id', $shipped)->update(['status' => 'shipped']);
        $this->assertRefused('shipped', $shipped, $this->street(['recipientFirstName' => 'Maria']), 500);
    }

    public function test_the_point_is_judged_by_our_own_tables(): void
    {
        $orderId = $this->place()->id();
        $inactive = $this->locker('9001', 'Closed', with: ['is_active' => 0]);
        $otherCourier = $this->locker('9002', 'Other courier', 'econt');
        $office = $this->locker('9003', 'An office', kind: 'office');

        foreach (['999999', (string) $inactive, (string) $otherCourier, (string) $office, 'x'] as $point) {
            $this->assertRefused('point_unavailable', $orderId, $this->toLocker(['pointId' => $point]), 300);
        }

        $this->assertRefused('point_unavailable', $orderId, $this->toLocker(['pointId' => DeliveryChangeRequest::KEEP_POINT]), 300);
        $this->assertRefused('point_required', $orderId, $this->toLocker(['pointId' => null]), 300);
    }

    // ---- what is stored -----------------------------------------------------------------------------------------------------------------------

    public function test_the_point_snapshot_is_written_replaced_and_deleted_and_the_placement_snapshot_is_untouched(): void
    {
        $orderId = $this->place()->id();
        $placement = DB::table('order_placement_snapshots')->where('order_id', $orderId)->get()->all();

        $this->change($orderId, $this->toLocker(), 300);

        $order = $this->fresh($orderId);
        $this->assertSame('boxnow', $order->carrierCode());
        $this->assertSame('5365', $order->pickupPointReference());
        $this->assertSame('Locker One', $order->pickupPointName());
        $this->assertSame('locker', $order->pickupPointKind());
        $this->assertNull($order->addressLine1());
        $this->assertSame(300, $order->shipping()->minorValue());
        $this->assertSame(['5365'], DB::table('order_pickup_points')->where('order_id', $orderId)->pluck('external_ref')->all());

        // The same method, another locker: the price stays even though the method's price moved.
        DB::table('shipping_methods')->where('id', (int) $this->lockerMethod)->update(['amount_minor' => 990]);
        $this->change($orderId, $this->toLocker(['pointId' => (string) $this->lockers[1]]), 300);

        $this->assertSame(300, $this->fresh($orderId)->shipping()->minorValue());
        $this->assertSame(['5366'], DB::table('order_pickup_points')->where('order_id', $orderId)->pluck('external_ref')->all());

        // Keeping the current point keeps its row, even when it has closed since.
        DB::table('shipping_pickup_points')->where('id', $this->lockers[1])->update(['is_active' => 0]);
        $this->change($orderId, $this->toLocker(['pointId' => DeliveryChangeRequest::KEEP_POINT, 'recipientFirstName' => 'Maria']), 300);
        $this->assertSame('5366', $this->fresh($orderId)->pickupPointReference());
        $this->assertSame(1, DB::table('order_pickup_points')->where('order_id', $orderId)->count());

        // A described point, then an address: no row.
        $this->change($orderId, $this->toLocker(['pointId' => null, 'describedPoint' => 'The locker by the school']), 300);
        $this->assertNull($this->fresh($orderId)->pickupPointReference());
        $this->assertSame('The locker by the school', $this->fresh($orderId)->pickupPointAddress());
        $this->assertSame(0, DB::table('order_pickup_points')->where('order_id', $orderId)->count());

        $this->change($orderId, $this->toLocker(), 300);
        $this->change($orderId, $this->street(), 500);
        $this->assertSame(0, DB::table('order_pickup_points')->where('order_id', $orderId)->count());
        $this->assertNull($this->fresh($orderId)->pickupPointReference());

        $this->assertEquals($placement, DB::table('order_placement_snapshots')->where('order_id', $orderId)->get()->all());
    }

    public function test_a_hand_typed_tracking_number_does_not_lock_and_is_cleared_only_when_asked_and_the_courier_changes(): void
    {
        $orderId = $this->place()->id();
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => 'HAND-1']);

        // The courier does not change: the toggle is ignored.
        $this->change($orderId, $this->street(['settlement' => 'Plovdiv', 'clearTrackingNumber' => true]), 500);
        $this->assertSame('HAND-1', DB::table('orders')->where('id', $orderId)->value('tracking_number'));

        $this->change($orderId, $this->toLocker(['clearTrackingNumber' => true]), 300);
        $this->assertNull(DB::table('orders')->where('id', $orderId)->value('tracking_number'));
    }

    public function test_the_history_row_and_the_hooks(): void
    {
        $orderId = $this->place()->id();
        $calls = [];

        foreach (['order.delivery_changed', 'order.edited'] as $name) {
            Hook::action($name, function (...$arguments) use (&$calls, $name): void {
                $calls[] = [$name, $arguments, DB::transactionLevel()];
            });
        }

        $level = DB::transactionLevel();
        $this->assertRefused('nothing_changed', $orderId, $this->street(), 500);
        $this->assertSame([], $calls, 'no hook on a refusal');

        $this->change($orderId, $this->street(['methodId' => $this->courierB, 'note' => 'phoned']), 800);

        $this->assertSame(['order.delivery_changed', 'order.edited'], array_column($calls, 0), 'once each');
        $this->assertSame($level, $calls[0][2], 'after the commit');
        $summary = $calls[0][1][1];
        $this->assertInstanceOf(DeliveryChangeSummary::class, $summary);
        $this->assertSame($this->courierA, $summary->oldMethodCode);
        $this->assertSame($this->courierB, $summary->newMethodCode);
        $this->assertSame([500, 800, 2500, 2800], [$summary->oldShippingMinor, $summary->newShippingMinor, $summary->oldTotalMinor, $summary->newTotalMinor]);
        $this->assertFalse($summary->priceOverridden);
        $this->assertSame(1, $calls[1][1][1]);

        $event = DB::table('order_events')->where('order_id', $orderId)->where('type', 'delivery_changed')->sole();
        $this->assertStringContainsString('Courier A', $event->reason);
        $this->assertStringContainsString('Courier B', $event->reason);
        $this->assertStringContainsString('Бележка: phoned', $event->reason);
    }

    public function test_a_change_touches_no_line_transaction_redemption_or_address_provenance(): void
    {
        $orderId = $this->place()->id();
        $counts = static fn (): array => array_map(static fn (string $table): int => DB::table($table)->count(), ['operational_sales_sale_lines', 'operational_sales_transactions', 'promotion_redemptions', 'payments']);
        $before = [$counts(), DB::table('orders')->where('id', $orderId)->value('address_id')];

        $this->change($orderId, $this->street(['settlement' => 'Plovdiv']), 500);

        $this->assertSame($before, [$counts(), DB::table('orders')->where('id', $orderId)->value('address_id')]);
        $this->assertNull(DB::table('order_events')->where('order_id', $orderId)->where('type', 'delivery_changed')->sole()->transaction_id);
    }

    public function test_a_kept_promotion_code_and_its_discount_are_untouched(): void
    {
        $orderId = $this->place()->id();
        DB::table('orders')->where('id', $orderId)->update(['applied_promotion_code' => 'ten', 'discount_minor' => 200, 'total_minor' => 2300]);
        DB::table('payments')->where('order_id', $orderId)->update(['amount_minor' => 2300]);

        $this->change($orderId, $this->street(['methodId' => $this->courierB]), 800);

        $row = DB::table('orders')->where('id', $orderId)->first();
        $this->assertSame(['ten', 200, 2600], [$row->applied_promotion_code, (int) $row->discount_minor, (int) $row->total_minor]);
        $this->assertSame([2600], $this->livePayments($orderId));
    }

    public function test_a_move_to_another_couriers_office_replaces_the_point_row(): void
    {
        $orderId = $this->place()->id();
        $this->change($orderId, $this->toLocker(), 300);

        $this->enableCourier('econt');
        $method = ShippingMethod::create($this->zoneId, 'Econt office', ShippingMethodKind::FLAT, 0, true, 300, [], null, 'econt', true, courier: 'econt', deliveryType: ShippingDeliveryType::OFFICE);
        app(ShippingMethodRepository::class)->save($method);
        $office = $this->locker('1127', 'Econt Centre', 'econt', 'office');

        $this->change($orderId, $this->toLocker(['kind' => 'office', 'methodId' => (string) $method->id(), 'pointId' => (string) $office]), 300);

        $this->assertSame('econt', $this->fresh($orderId)->carrierCode());
        $this->assertSame([['econt', '1127']], DB::table('order_pickup_points')->where('order_id', $orderId)->get()->map(fn (object $row): array => [$row->carrier_code, $row->external_ref])->all());
    }

    public function test_fields_the_domain_refuses_and_a_failing_money_step_write_nothing(): void
    {
        $orderId = $this->place()->id();
        $before = $this->snapshot($orderId);
        $fired = 0;
        Hook::action('order.delivery_changed', function () use (&$fired): void {
            $fired++;
        });

        try {
            $this->change($orderId, $this->street(['addressLine1' => null, 'settlement' => 'Plovdiv']), 500);
            $this->fail('a street address without a street must be refused');
        } catch (InvalidArgumentException) {
            $this->assertEquals($before, $this->snapshot($orderId));
        }

        $this->app->bind('payment.adapter.cash_on_delivery', fn () => new class implements PaymentMethodAdapter
        {
            public function charge(Money $amount, PaymentContext $context): PaymentAttemptResult
            {
                throw new RuntimeException('Simulated failure in the money step.');
            }

            public function refund(Payment $original, Money $amount, PaymentContext $context): PaymentRefundAttemptResult
            {
                throw new RuntimeException('Not exercised.');
            }

            public function isOffline(): bool
            {
                return true;
            }
        });

        try {
            $this->change($orderId, $this->street(['methodId' => $this->courierB]), 800);
            $this->fail('the adapter failure must propagate');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated failure in the money step.', $e->getMessage());
        }

        $this->assertEquals($before, $this->snapshot($orderId), 'the delivery, price, payment and history are rolled back together');
        $this->assertSame(0, $fired);
    }

    // ---- the page -----------------------------------------------------------------------------------------------------------------------------

    private function target(): TestAction
    {
        return TestAction::make('change_delivery')->schemaComponent(true, 'infolist');
    }

    private function page(string $orderId): Testable
    {
        app()->forgetScopedInstances();

        return Livewire::test(ViewOrder::class, ['record' => $orderId]);
    }

    private function dialog(string $orderId): Testable
    {
        $component = $this->page($orderId);
        $component->mountAction($this->target());
        $this->assertNotEmpty($component->instance()->mountedActions, 'change_delivery did not mount');

        return $component;
    }

    private function lastNotificationBody(): ?string
    {
        $component = new Notifications;
        $component->mount();

        return $component->notifications->last()?->getBody();
    }

    public function test_the_dialog_is_prefilled_and_a_method_change_is_saved_through_it(): void
    {
        $this->actingAsStaff('Administrator');
        $orderId = $this->place()->id();

        $component = $this->dialog($orderId);
        $data = $component->instance()->mountedActions[0]['data'];
        $this->assertSame('address', $data['kind']);
        $this->assertSame('BG', $data['country']);
        $this->assertSame('Sofia', $data['city']);
        $this->assertSame($this->courierA, (string) $data['method_id']);
        $this->assertSame(500, $data['expected_minor']);

        $component->fillForm(['method_id' => $this->courierB])->callMountedAction()->assertHasNoFormErrors();

        $this->assertSame(800, $this->fresh($orderId)->shipping()->minorValue());
        $component->assertNotified(__('orders.delivery_change.done', ['id' => $orderId]));
    }

    public function test_the_dialog_changes_to_a_locker_and_opens_with_the_current_one(): void
    {
        $this->actingAsStaff('Administrator');
        $orderId = $this->place()->id();

        $this->dialog($orderId)
            ->fillForm(['kind' => 'locker'])
            ->fillForm(['method_id' => $this->lockerMethod])
            ->fillForm(['point_id' => (string) $this->lockers[0]])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame('5365', $this->fresh($orderId)->pickupPointReference());

        $data = $this->dialog($orderId)->instance()->mountedActions[0]['data'];
        $this->assertSame('locker', $data['kind']);
        $this->assertSame(DeliveryChangeRequest::KEEP_POINT, $data['point_id']);
        $this->assertSame('Sofia', $data['city']);
    }

    public function test_the_dialog_refuses_a_bad_phone_and_an_unknown_country(): void
    {
        $this->actingAsStaff('Administrator');
        $orderId = $this->place()->id();

        $this->dialog($orderId)->fillForm(['phone' => '088812345'])->callMountedAction()->assertHasFormErrors(['phone']);
        $this->dialog($orderId)->fillForm(['country' => 'ZZ'])->callMountedAction()->assertHasFormErrors(['country']);

        $this->assertSame(0, $this->fresh($orderId)->editRevision());
    }

    public function test_a_stale_dialog_writes_nothing(): void
    {
        $this->actingAsStaff('Administrator');
        $orderId = $this->place()->id();
        $component = $this->dialog($orderId);

        $this->change($orderId, $this->street(['settlement' => 'Varna']), 500);
        $component->fillForm(['recipient_first_name' => 'Maria'])->callMountedAction();

        $this->assertSame(__('orders.delivery_change.refused.stale', ['id' => $orderId]), $this->lastNotificationBody());
        $this->assertSame('Guest', $this->fresh($orderId)->recipientFirstName());
    }

    public function test_a_locked_order_has_the_button_disabled_with_a_line_under_the_card(): void
    {
        $this->actingAsStaff('Administrator');
        $orderId = $this->place()->id();
        DB::table('payments')->where('order_id', $orderId)->update(['status' => PaymentStatus::CAPTURED->value, 'confirmed_at' => now()]);

        $this->page($orderId)
            ->assertActionVisible($this->target())
            ->assertActionDisabled($this->target())
            ->assertSee(__('orders.delivery_change.locked.settled'));
    }

    public function test_the_action_is_hidden_without_order_manage_and_for_a_cancelled_order(): void
    {
        $orderId = $this->place()->id();

        $this->actingAsCustomRole([\EasyCo\Staff\Enums\Permission::ORDER_VIEW]);
        $this->page($orderId)->assertDontSee(__('orders.delivery_change.action'));

        $this->actingAsStaff('Administrator');
        DB::table('orders')->where('id', $orderId)->update(['status' => 'cancelled']);
        $this->page($orderId)->assertDontSee(__('orders.delivery_change.action'));
    }

    public function test_the_dialog_warns_about_a_hand_typed_tracking_number_and_a_described_office(): void
    {
        $this->actingAsStaff('Administrator');
        $orderId = $this->place()->id();
        DB::table('orders')->where('id', $orderId)->update(['tracking_number' => 'HAND-1']);

        $component = $this->dialog($orderId);
        $html = $component->getMountedActionModalHtml();
        $this->assertStringContainsString(e(__('orders.delivery_change.tracking_warning', ['number' => 'HAND-1'])), $html);
        $this->assertStringNotContainsString(e(__('orders.delivery_change.no_one_click')), $html);

        $html = $component->fillForm(['kind' => 'locker'])->fillForm(['method_id' => $this->lockerMethod])->fillForm(['manual' => true])->getMountedActionModalHtml();
        $this->assertStringContainsString(e(__('orders.delivery_change.no_one_click')), $html);
        $this->assertStringContainsString(e(__('orders.delivery_change.fields.clear_tracking')), $html);
    }

    public function test_a_price_that_moved_while_the_dialog_was_open_is_shown_and_saving_again_accepts_it(): void
    {
        $this->actingAsStaff('Administrator');
        $orderId = $this->place()->id();
        $component = $this->dialog($orderId)->fillForm(['method_id' => $this->courierB]);
        DB::table('shipping_methods')->where('id', (int) $this->courierB)->update(['amount_minor' => 850]);
        app()->forgetScopedInstances();

        $component->callMountedAction();

        $this->assertSame(__('orders.delivery_change.refused.price_changed', ['price' => app(\App\Services\PriceDisplayFormatter::class)->format('8.50', Money::fromMinorUnits(850, 'EUR')->currency())]), $this->lastNotificationBody());
        $this->assertSame(500, $this->fresh($orderId)->shipping()->minorValue(), 'nothing saved yet');

        $component->callMountedAction();
        $this->assertSame(850, $this->fresh($orderId)->shipping()->minorValue());
    }

    public function test_with_settlement_data_the_place_is_picked_from_the_list_and_the_locker_of_that_settlement_is_saved(): void
    {
        $this->actingAsStaff('Administrator');
        $orderId = $this->place()->id();
        $sofia = (int) DB::table('shipping_settlements')->insertGetId([
            'country_code' => 'BG', 'name' => 'Sofia', 'name_key' => BgPostcodes::normalise('Sofia'), 'region_code' => '',
            'part' => '', 'postcodes' => json_encode(['1000']), 'source' => 'postcodes', 'is_split' => false,
        ]);
        DB::table('shipping_pickup_points')->update(['settlement_id' => $sofia]);

        $component = $this->dialog($orderId);
        $this->assertSame((string) $sofia, (string) $component->instance()->mountedActions[0]['data']['settlement_key']);

        $component->fillForm(['kind' => 'locker'])
            ->fillForm(['method_id' => $this->lockerMethod])
            ->fillForm(['point_id' => (string) $this->lockers[1]])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $order = $this->fresh($orderId);
        $this->assertSame(['5366', 'Sofia', 300], [$order->pickupPointReference(), $order->settlement(), $order->shipping()->minorValue()]);
        $this->assertSame((string) $sofia, (string) $this->dialog($orderId)->instance()->mountedActions[0]['data']['settlement_key']);
    }

    // ---- the manual price (stage 4a) -----------------------------------------------------------------------------------------------------------

    private function priced(string $price, array $with = []): DeliveryChangeRequest
    {
        return $this->street($with + ['overridePrice' => $price, 'overrideReason' => 'agreed on the phone']);
    }

    private function override(string $orderId, DeliveryChangeRequest $request, int $expectedShippingMinor): void
    {
        app(OrderDeliveryChanger::class)->change($orderId, $this->fresh($orderId)->editRevision(), $expectedShippingMinor, $request, new DateTimeImmutable, true);
    }

    private function isManual(string $orderId): bool
    {
        return (bool) DB::table('orders')->where('id', $orderId)->value('shipping_price_is_manual');
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function manualPrices(): array
    {
        return ['lower' => ['2.00', 200], 'higher, with a comma' => ['12,50', 1250], 'zero' => ['0', 0]];
    }

    #[DataProvider('manualPrices')]
    public function test_a_price_only_change_is_saved_and_the_pending_payment_follows(string $typed, int $minor): void
    {
        $orderId = $this->place()->id();

        $this->override($orderId, $this->priced($typed), $minor);

        $order = $this->fresh($orderId);
        $this->assertSame([$minor, 2000 + $minor], [$order->shipping()->minorValue(), $order->total()->minorValue()]);
        $this->assertSame([$this->courierA, 'Courier A'], [$order->shippingMethodCode(), $order->shippingMethodName()]);
        $this->assertSame([2000 + $minor], $this->livePayments($orderId));
        $this->assertTrue($this->isManual($orderId));
    }

    public function test_the_manual_price_stays_for_the_same_method_and_a_method_change_recalculates(): void
    {
        $orderId = $this->place()->id();
        $this->override($orderId, $this->priced('2.00'), 200);

        $this->change($orderId, $this->street(['settlement' => 'Plovdiv']), 200);
        $this->assertSame(200, $this->fresh($orderId)->shipping()->minorValue());
        $this->assertTrue($this->isManual($orderId));

        $this->change($orderId, $this->street(['settlement' => 'Plovdiv', 'methodId' => $this->courierB]), 800);
        $this->assertSame(800, $this->fresh($orderId)->shipping()->minorValue());
        $this->assertFalse($this->isManual($orderId));
    }

    public function test_an_override_with_a_method_change_records_the_computed_and_the_charged_price(): void
    {
        $orderId = $this->place()->id();
        $summaries = [];
        Hook::action('order.delivery_changed', function (Order $order, DeliveryChangeSummary $summary) use (&$summaries): void {
            $summaries[] = $summary;
        });

        $this->override($orderId, $this->priced('1.00', ['methodId' => $this->courierB]), 100);

        $order = $this->fresh($orderId);
        $this->assertSame([100, 2100, $this->courierB, 'Courier B'], [$order->shipping()->minorValue(), $order->total()->minorValue(), $order->shippingMethodCode(), $order->shippingMethodName()]);
        $this->assertTrue($summaries[0]->priceOverridden);
        $this->assertSame([500, 800, 100], [$summaries[0]->oldShippingMinor, $summaries[0]->computedShippingMinor, $summaries[0]->newShippingMinor]);

        $money = static fn (string $amount): string => app(\App\Services\PriceDisplayFormatter::class)->format($amount, Money::fromMinorUnits(0, 'EUR')->currency());
        $this->assertStringContainsString(
            'Цена: '.$money('5.00').' → '.$money('1.00').' (ръчно, изчислена '.$money('8.00').'; причина: agreed on the phone).',
            DB::table('order_events')->where('order_id', $orderId)->where('type', 'delivery_changed')->value('reason'),
        );
    }

    public function test_a_manual_price_is_refused_without_permission_reason_or_a_valid_amount(): void
    {
        $orderId = $this->place()->id();

        $this->assertRefused('price_not_allowed', $orderId, $this->priced('2.00'), 200);

        $before = $this->snapshot($orderId);
        $cases = [
            [$this->priced('2.00', ['overrideReason' => '  ']), 'price_reason_required'],
            [$this->priced('-1'), 'price_invalid'],
            [$this->priced('abc'), 'price_invalid'],
            [$this->priced(''), 'price_invalid'],
            [$this->priced('5.00'), 'nothing_changed'],
        ];

        foreach ($cases as [$request, $code]) {
            try {
                $this->override($orderId, $request, 500);
                $this->fail('expected '.$code);
            } catch (DeliveryChangeRefusedException $e) {
                $this->assertSame($code, $e->reason);
            }
        }

        $this->assertEquals($before, $this->snapshot($orderId));
    }

    public function test_an_override_that_makes_the_total_zero_only_voids_the_pending_payment(): void
    {
        $orderId = $this->place()->id();
        DB::table('orders')->where('id', $orderId)->update(['discount_minor' => 2000, 'total_minor' => 500]);
        DB::table('payments')->where('order_id', $orderId)->update(['amount_minor' => 500]);

        $this->override($orderId, $this->priced('0.00'), 0);

        $this->assertSame(0, $this->fresh($orderId)->total()->minorValue());
        $this->assertSame([], $this->livePayments($orderId));
    }

    public function test_a_never_answered_payment_refuses_a_manual_price(): void
    {
        $orderId = $this->place()->id();
        DB::table('payments')->where('order_id', $orderId)->delete();
        app(PaymentRepository::class)->save(Payment::create($orderId, 'cash_on_delivery', Money::fromMinorUnits(2500, 'EUR'), PaymentStatus::PENDING));

        $this->expectExceptionObject(DeliveryChangeRefusedException::because('payment_not_answered'));
        $this->override($orderId, $this->priced('2.00'), 200);
    }

    public function test_the_next_voucher_collects_the_total_with_the_manual_price(): void
    {
        $orderId = $this->place()->id();
        $this->override($orderId, $this->toLocker(['overridePrice' => '7.25', 'overrideReason' => 'agreed']), 725);

        $this->assertSame(2725, app(\App\Shipments\ShipmentRequestAssembler::class)->codMinor($orderId));
    }

    public function test_the_dialog_saves_a_manual_price_and_says_when_it_will_be_dropped(): void
    {
        $this->actingAsStaff('Administrator');
        $orderId = $this->place()->id();

        $component = $this->dialog($orderId)->fillForm(['override' => true]);
        $this->assertSame('5.00', $component->instance()->mountedActions[0]['data']['override_price']);

        $component->fillForm(['override_price' => 'x'])->callMountedAction()->assertHasFormErrors(['override_price', 'override_reason']);

        $component->fillForm(['override_price' => '2.00', 'override_reason' => 'agreed']);
        $html = $component->getMountedActionModalHtml();
        $money = static fn (string $amount): string => app(\App\Services\PriceDisplayFormatter::class)->format($amount, Money::fromMinorUnits(0, 'EUR')->currency());
        $this->assertStringContainsString(e(__('orders.delivery_change.preview.computed', ['price' => $money('5.00')])), $html);
        $this->assertStringContainsString(e(__('orders.delivery_change.preview.manual', ['price' => $money('2.00'), 'difference' => '−'.$money('3.00')])), $html);

        $component->callMountedAction()->assertHasNoFormErrors()->assertNotified(__('orders.delivery_change.done', ['id' => $orderId]));
        $this->assertSame(200, $this->fresh($orderId)->shipping()->minorValue());

        $html = $this->dialog($orderId)->fillForm(['method_id' => $this->courierB])->getMountedActionModalHtml();
        $this->assertStringContainsString(e(__('orders.delivery_change.preview.manual_dropped')), $html);
    }

    public function test_without_order_discount_the_field_is_hidden_and_a_forced_price_is_refused(): void
    {
        $this->actingAsCustomRole([\EasyCo\Staff\Enums\Permission::ORDER_VIEW, \EasyCo\Staff\Enums\Permission::ORDER_MANAGE]);
        $orderId = $this->place()->id();

        $component = $this->dialog($orderId);
        $this->assertStringNotContainsString(e(__('orders.delivery_change.fields.override')), $component->getMountedActionModalHtml());

        $component->set('mountedActions.0.data.override', true)
            ->set('mountedActions.0.data.override_price', '0')
            ->set('mountedActions.0.data.override_reason', 'forced')
            ->fillForm(['recipient_first_name' => 'Maria'])
            ->callMountedAction();

        $this->assertSame(__('orders.delivery_change.refused.price_not_allowed'), $this->lastNotificationBody());
        $this->assertSame([0, 500], [$this->fresh($orderId)->editRevision(), $this->fresh($orderId)->shipping()->minorValue()]);
    }

    public function test_a_street_order_shows_no_voucher_block(): void
    {
        $this->actingAsStaff('Administrator');
        $orderId = $this->place()->id();
        DB::table('orders')->where('id', $orderId)->update(['status' => 'confirmed', 'carrier_code' => 'boxnow']);
        app(\App\Settings\Contracts\SiteSettingsRepository::class)->set('couriers.boxnow.waybills', 'one_click');

        $this->page($orderId)->assertDontSee(__('shipments.block.heading'));
    }
}
