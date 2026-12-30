<?php

namespace Tests\Feature\Shipments;

use App\Services\OrderPaymentConfirmer;
use App\Services\CheckoutInput;
use App\Services\CheckoutOrchestrator;
use App\Services\DeliveryChange\DeliveryChangeRequest;
use App\Services\DeliveryChange\OrderDeliveryChanger;
use App\Services\OrderCurrentLinesResolver;
use App\Services\OrderEditor;
use App\Services\OrderPromotionCodeChange;
use App\Services\OrderStatusChanger;
use App\Services\RefundRequest;
use App\Shipments\CollectOnDelivery;
use App\Shipments\CollectOnDeliveryRow;
use App\Shipments\CollectOnDeliveryRowKind;
use App\Shipments\CollectOnDeliveryRows;
use App\Shipments\ShipmentRefusedException;
use App\Shipments\VoucherMessages;
use DateTimeImmutable;
use EasyCo\Address\Enums\AddressDeliveryType;
use EasyCo\Cart\Cart;
use EasyCo\Cart\CartLineAdder;
use EasyCo\Cart\Contracts\CartRepository;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Product;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\StockLevel;
use EasyCo\OperationalSales\SaleLine;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Order;
use EasyCo\Pricing\Contracts\PriceListItemRepository;
use EasyCo\Pricing\Contracts\PriceListRepository;
use EasyCo\Pricing\Enums\PriceListItemTargetType;
use EasyCo\Pricing\Enums\PriceListMode;
use EasyCo\Pricing\Money;
use EasyCo\Pricing\Price;
use EasyCo\Pricing\PriceList;
use EasyCo\Pricing\PriceListItem;
use EasyCo\Promotions\Contracts\PromotionRepository;
use EasyCo\Promotions\Enums\PromotionDiscountType;
use EasyCo\Promotions\Promotion;
use EasyCo\Shipping\Contracts\ShippingMethodRepository;
use EasyCo\Shipping\Contracts\ShippingZoneRepository;
use EasyCo\Shipping\Enums\ShippingMethodKind;
use EasyCo\Shipping\ShippingMethod;
use EasyCo\Shipping\ShippingZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * module_api 1.11 (CollectOnDeliveryRows): the rows behind the amount to collect add up to it, or there are none. Orders are placed, edited, delivery-changed and
 * returned through the real services. Prices: A 10.00, B 5.00, C to E 3.33.
 */
class CollectOnDeliveryRowsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> */
    private array $variations = [];

    private string $paid = '';

    private string $free = '';

    protected function setUp(): void
    {
        parent::setUp();

        $zone = ShippingZone::create('Bulgaria', 0, ['BG']);
        app(ShippingZoneRepository::class)->save($zone);

        foreach (['paid' => ShippingMethodKind::FLAT, 'free' => ShippingMethodKind::FREE] as $key => $kind) {
            $method = ShippingMethod::create((string) $zone->id(), $key, $kind, $key === 'paid' ? 0 : 1, true, $kind === ShippingMethodKind::FLAT ? 500 : null);
            app(ShippingMethodRepository::class)->save($method);
            $this->{$key} = (string) $method->id();
        }

        $list = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
        app(PriceListRepository::class)->save($list);

        foreach (['A' => '10.00', 'B' => '5.00', 'C' => '3.33', 'D' => '3.33', 'E' => '3.33', 'F' => '1.00', 'G' => '1.00', 'H' => '1.00', 'I' => '1.00', 'J' => '1.00'] as $key => $price) {
            $product = Product::createSimple("Product {$key}", "SKU-{$key}", 'cod-rows-'.strtolower($key), createdAt: now()->toDateTimeImmutable());
            $product->publish();
            app(ProductRepository::class)->save($product);
            $id = $this->variations[$key] = $product->variations()[0]->id();
            app(PriceListItemRepository::class)->save(new PriceListItem(null, $list->id(), PriceListItemTargetType::VARIATION, $id, Price::exclusiveOfTax(Money::fromDecimal($price, 'EUR'), 0)));
            app(StockLevelRepository::class)->save(StockLevel::forVariation($id, 30));
        }
    }

    public function test_one_line_with_a_quantity_and_free_delivery(): void
    {
        $order = $this->place(['A' => 3], free: true);

        $this->assertSame([['goods', 'Product A', 3, 3000]], $this->rows($order));
    }

    public function test_several_lines_and_paid_delivery_as_its_own_row_with_no_name(): void
    {
        $order = $this->place(['A' => 2, 'B' => 3]);

        $this->assertSame([['goods', 'Product A', 2, 2000], ['goods', 'Product B', 3, 1500], ['delivery', null, 1, 500]], $this->rows($order));
        $this->assertSame(4000, app(CollectOnDelivery::class)->minor((string) $order->id()));
    }

    public function test_a_promotion_code_split_with_odd_cents(): void
    {
        $promotion = Promotion::create(code: 'TEN', discountType: PromotionDiscountType::PERCENTAGE, percentageBasisPoints: 1000);
        app(PromotionRepository::class)->save($promotion);
        $order = $this->place(['C' => 1, 'D' => 1, 'E' => 1], 'TEN');

        $rows = $this->rows($order);
        $goods = array_column(array_slice($rows, 0, 3), 3);
        $stored = DB::table('operational_sales_sale_lines')->orderBy('id')->pluck('net_paid_amount_minor')->map(static fn ($v): int => (int) $v)->all();

        $this->assertSame($stored, $goods, 'the stored net of each line, never split again');
        $this->assertCount(2, array_unique($goods), 'the discount does not divide evenly');
        $this->assertSame(app(CollectOnDelivery::class)->minor((string) $order->id()), array_sum(array_column($rows, 3)));
    }

    public function test_a_line_discount_and_a_row_that_costs_nothing(): void
    {
        $this->actingAsAdministrator();
        $order = $this->place(['A' => 2, 'B' => 1]);

        $this->edit($order, [['change' => 'discount', 'originatingLine' => $this->line($order, 'A'), 'discretionaryDiscount' => Money::fromMinorUnits(300, 'EUR')]]);
        $this->assertSame([['goods', 'Product A', 2, 1700], ['goods', 'Product B', 1, 500], ['delivery', null, 1, 500]], $this->sorted($order));

        $this->edit($order, [['change' => 'discount', 'originatingLine' => $this->line($order, 'B'), 'discretionaryDiscount' => Money::fromMinorUnits(500, 'EUR')]]);
        $this->assertSame([['goods', 'Product A', 2, 1700], ['goods', 'Product B', 1, 0], ['delivery', null, 1, 500]], $this->sorted($order), 'a free row is still a row');
    }

    public function test_an_edited_order_gives_its_current_lines_and_the_reissued_amount(): void
    {
        $order = $this->place(['A' => 2, 'B' => 3]);

        $this->edit($order, [['change' => 'change_quantity', 'originatingLine' => $this->line($order, 'A'), 'quantity' => 1]]);
        $this->edit($order, [['change' => 'remove', 'originatingLine' => $this->line($order, 'B')]]);

        $this->assertSame([['goods', 'Product A', 1, 1000], ['delivery', null, 1, 500]], $this->rows($order));
        $this->assertSame(1500, app(CollectOnDelivery::class)->minor((string) $order->id()));
    }

    public function test_a_delivery_price_set_by_hand(): void
    {
        $this->actingAsAdministrator();
        $order = $this->place(['A' => 1]);

        app(OrderDeliveryChanger::class)->change((string) $order->id(), $this->fresh($order)->editRevision(), 735, new DeliveryChangeRequest(
            kind: 'address', recipientFirstName: 'Guest', recipientLastName: 'Buyer', phone: '+359888000000', country: 'BG', settlement: 'Sofia',
            addressLine1: 'Vitosha Blvd 1', methodId: $this->paid, overridePrice: '7.35', overrideReason: 'agreed by phone',
        ), new DateTimeImmutable, true); // true: the caller may set the price (SEC-4b checks the right too)

        $this->assertSame([['goods', 'Product A', 1, 1000], ['delivery', null, 1, 735]], $this->rows($order));
    }

    public function test_returned_units_leave_the_rows_and_the_amount_together(): void
    {
        $order = $this->shipped($this->place(['A' => 3, 'B' => 1]));

        $this->returnUnits($order, 'A', 1);
        $this->assertSame([['goods', 'Product A', 2, 2000], ['goods', 'Product B', 1, 500], ['delivery', null, 1, 500]], $this->rows($order), 'partly returned');

        $this->returnUnits($order, 'B', 1);
        $this->assertSame([['goods', 'Product A', 2, 2000], ['delivery', null, 1, 500]], $this->rows($order), 'a line returned in full is left out');
    }

    /** The one way found through the shop's own services to make the amount and the rows differ. */
    public function test_a_return_that_also_gives_delivery_back_no_longer_adds_up(): void
    {
        $order = $this->shipped($this->place(['A' => 2]));

        $this->returnUnits($order, 'A', 1, new RefundRequest(shipping: Money::fromMinorUnits(200, 'EUR')));

        $this->assertSame(1300, app(CollectOnDelivery::class)->minor((string) $order->id()), '25.00 - 10.00 goods - 2.00 delivery');
        $this->assertMismatch($order);
    }

    public function test_a_prepaid_order_has_no_rows(): void
    {
        $order = $this->place(['A' => 1], method: 'bank_transfer');
        app(OrderPaymentConfirmer::class)->confirm((string) DB::table('payments')->where('order_id', $order->id())->value('id'), new DateTimeImmutable);

        $this->assertNull(app(CollectOnDeliveryRows::class)->forOrder($order));
    }

    public function test_an_unpaid_bank_transfer_is_not_prepaid(): void
    {
        $this->assertRefusal('cod_state_unclear', $this->place(['A' => 1], method: 'bank_transfer'));
    }

    public function test_an_unclear_cash_on_delivery_is_the_amounts_own_refusal(): void
    {
        $order = $this->place(['A' => 1]);
        DB::table('payments')->where('order_id', $order->id())->update(['voided_at' => now()]);

        $this->assertRefusal('cod_state_unclear', $order);
    }

    public function test_an_amount_the_rows_do_not_add_up_to(): void
    {
        $order = $this->place(['A' => 1]);
        DB::table('payments')->where('order_id', $order->id())->update(['amount_minor' => 1501]);

        $this->assertMismatch($order);
    }

    public function test_a_line_without_its_stored_name_or_net_amount(): void
    {
        foreach ([['net_paid_amount_minor' => null, 'net_paid_amount_currency' => null], ['product_name' => null]] as $missing) {
            $order = $this->place(['A' => 1]);
            DB::table('operational_sales_sale_lines')->where('transaction_id', $order->transactionId())->update($missing);

            $this->assertMismatch($order);
        }
    }

    public function test_the_refusal_is_worded_in_both_languages(): void
    {
        foreach (['bg' => 'Сборът на артикулите и доставката не съвпада с наложения платеж. Проверете поръчката.', 'en' => 'The total of the items and the delivery does not match the cash on delivery. Check the order.'] as $locale => $text) {
            app()->setLocale($locale);
            $this->assertSame($text, VoucherMessages::reason('cod_rows_mismatch', 'boxnow'));
        }
    }

    public function test_the_queries_do_not_grow_with_the_lines(): void
    {
        $count = function (Order $order): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            app(CollectOnDeliveryRows::class)->forOrder($order);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $one = $this->fresh($this->place(['A' => 1]));
        $ten = $this->fresh($this->place(array_fill_keys(array_keys($this->variations), 1)));

        $this->assertSame([5, 5], [$count($one), $count($ten)]);

        $returned = $this->shipped($this->place(['A' => 2, 'B' => 2]));
        $this->returnUnits($returned, 'A', 1);
        $this->returnUnits($returned, 'B', 1);
        $this->assertSame(6, $count($this->fresh($returned)), 'one read of the returned shares, for however many lines');
    }

    /** @param array<string, int> $lines */
    private function place(array $lines, ?string $code = null, bool $free = false, string $method = 'cash_on_delivery'): Order
    {
        $cart = Cart::forGuest((string) Str::uuid(), new DateTimeImmutable('+10 days'));

        foreach ($lines as $key => $quantity) {
            app(CartLineAdder::class)->addLine($cart, $this->variations[$key], $quantity, null, null);
        }

        if ($code !== null) {
            $cart->applyPromotionCode($code);
            app(CartRepository::class)->save($cart);
        }

        return app(CheckoutOrchestrator::class)->place(new CheckoutInput(
            cartId: $cart->id(), email: 'guest@example.com', recipientFirstName: 'Guest', recipientLastName: 'Buyer', phone: '+359888000000',
            paymentMethod: $method, accountId: null, guestCartToken: app(CartRepository::class)->findById($cart->id())?->sessionToken(),
            addressId: null, deliveryType: AddressDeliveryType::STREET_ADDRESS, country: 'BG', city: 'Sofia', addressLine1: 'Vitosha Blvd 1',
            shippingMethodId: $free ? $this->free : $this->paid, quoteHandle: 'qh_'.str_repeat('a', 40), expectedShippingMinor: $free ? 0 : 500,
        ), new DateTimeImmutable('2026-09-29 12:00:00'))->order();
    }

    private function fresh(Order $order): Order
    {
        return app(OrderRepository::class)->findById((string) $order->id());
    }

    /** @return list<array{string, ?string, int, int}> */
    private function rows(Order $order): array
    {
        return array_map(static fn (CollectOnDeliveryRow $r): array => [$r->kind->value, $r->name, $r->quantity, $r->totalMinor], app(CollectOnDeliveryRows::class)->forOrder($this->fresh($order)));
    }

    /** An edit puts a replaced line after the kept ones: goods by name, delivery last. */
    private function sorted(Order $order): array
    {
        $rows = $this->rows($order);
        usort($rows, static fn (array $a, array $b): int => [$a[0] === CollectOnDeliveryRowKind::DELIVERY->value, $a[1]] <=> [$b[0] === CollectOnDeliveryRowKind::DELIVERY->value, $b[1]]);

        return $rows;
    }

    private function line(Order $order, string $key): SaleLine
    {
        foreach (app(OrderCurrentLinesResolver::class)->resolve($this->fresh($order)) as $line) {
            if ($line->priceableId() === $this->variations[$key]) {
                return $line;
            }
        }

        $this->fail("no current line {$key}");
    }

    /** @param list<array<string, mixed>> $changes */
    private function edit(Order $order, array $changes): void
    {
        app(OrderEditor::class)->apply(
            orderId: (string) $order->id(), expectedRevision: $this->fresh($order)->editRevision(), lineChanges: $changes,
            promotionCode: OrderPromotionCodeChange::unchanged(), editedBy: null, editedByName: null, reason: null, occurredAt: new DateTimeImmutable('2026-09-30 10:00:00'),
        );
    }

    private function shipped(Order $order): Order
    {
        DB::table('orders')->where('id', $order->id())->update(['status' => 'shipped']);

        return $order;
    }

    private function returnUnits(Order $order, string $key, int $quantity, ?RefundRequest $refund = null): void
    {
        $lineId = DB::table('operational_sales_sale_lines')->where('transaction_id', $order->transactionId())->where('priceable_id', $this->variations[$key])->value('id');

        app(OrderStatusChanger::class)->recordReturn((string) $order->id(), [['originatingSaleLineId' => (string) $lineId, 'quantityReturned' => $quantity, 'restock' => true]], new DateTimeImmutable('2026-10-01 10:00:00'), null, $refund);
    }

    private function assertMismatch(Order $order): void
    {
        $this->assertRefusal('cod_rows_mismatch', $order);
    }

    private function assertRefusal(string $reason, Order $order): void
    {
        try {
            app(CollectOnDeliveryRows::class)->forOrder($this->fresh($order));
            $this->fail('expected '.$reason);
        } catch (ShipmentRefusedException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }
}
