<?php

namespace Tests\Feature;

use App\Services\CheckoutInput;
use App\Services\CheckoutLinePricer;
use App\Services\CheckoutOrchestrator;
use App\Services\Exceptions\PromotionNoLongerValidException;
use App\Services\Exceptions\StaleOrderEditException;
use App\Services\OrderEditor;
use App\Services\OrderPaymentConfirmer;
use App\Services\OrderPromotionCodeChange;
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
use EasyCo\OperationalSales\Contracts\TransactionRepository;
use EasyCo\OperationalSales\Enums\SaleLineType;
use EasyCo\OperationalSales\SaleLine;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\Exceptions\OrderNotEditableException;
use EasyCo\Order\Order;
use EasyCo\Order\Persistence\Eloquent\OrderModel;
use EasyCo\Payment\Contracts\PaymentMethodAdapter;
use EasyCo\Payment\Contracts\PaymentRepository;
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
use EasyCo\Promotions\Contracts\PromotionRedemptionRepository;
use EasyCo\Promotions\Contracts\PromotionRepository;
use EasyCo\Promotions\Enums\PromotionDiscountType;
use EasyCo\Promotions\Promotion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\ProvidesCheckoutShipping;
use Tests\TestCase;

/**
 * order-editing-design.md §5-§9, stage 3b — App\Services\OrderEditor::apply()
 * against a REAL database, on orders placed through the REAL
 * CheckoutOrchestrator (so the promotion, redemption and payment state each
 * scenario starts from is genuine, not hand-built).
 *
 * Fixture: variation A at 10.00, B at 5.00, C at 8.00, D at 15.00, each with
 * stock 20. The default order is A x2 (20.00) + B x3 (15.00) = 35.00,
 * cash-on-delivery, so a real PENDING, answered payment for 35.00 exists.
 */
class OrderEditorTest extends TestCase
{
    use RefreshDatabase;
    use ProvidesCheckoutShipping;

    private static int $productCounter = 0;

    private ?PriceList $priceList = null;

    /** @var array<string, string> */
    private array $variations = [];

    private function at(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-09-30 10:00:00');
    }

    private function money(int $minor): Money
    {
        return Money::fromMinorUnits($minor, 'EUR');
    }

    private function variation(string $key, string $price, int $stock = 20): string
    {
        self::$productCounter++;
        $suffix = (string) self::$productCounter;

        $product = Product::createSimple("Product {$suffix}", "SKU-{$suffix}", "order-editor-{$suffix}", createdAt: now()->toDateTimeImmutable());
        $product->publish(); // SEC-2: only an ACTIVE product can be sold
        app(ProductRepository::class)->save($product);
        $variationId = $product->variations()[0]->id();

        if ($this->priceList === null) {
            $this->priceList = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
            app(PriceListRepository::class)->save($this->priceList);
        }

        app(PriceListItemRepository::class)->save(new PriceListItem(
            null,
            $this->priceList->id(),
            PriceListItemTargetType::VARIATION,
            $variationId,
            Price::exclusiveOfTax(Money::fromDecimal($price, 'EUR'), 0),
        ));
        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, $stock));

        return $this->variations[$key] = $variationId;
    }

    private function fixtures(): void
    {
        $this->variation('A', '10.00');
        $this->variation('B', '5.00');
        $this->variation('C', '8.00');
        $this->variation('D', '15.00');
    }

    private function promotion(string $code, int $basisPoints = 1000, ?int $minimumSpendMinor = null, ?int $maximumSpendMinor = null): Promotion
    {
        $promotion = Promotion::create(
            code: $code,
            discountType: PromotionDiscountType::PERCENTAGE,
            percentageBasisPoints: $basisPoints,
            minimumSpend: $minimumSpendMinor !== null ? $this->money($minimumSpendMinor) : null,
            maximumSpend: $maximumSpendMinor !== null ? $this->money($maximumSpendMinor) : null,
        );
        app(PromotionRepository::class)->save($promotion);

        return $promotion;
    }

    /**
     * @param  array<string, int>  $lines  fixture key => quantity
     */
    private function place(array $lines = ['A' => 2, 'B' => 3], ?string $code = null, string $method = 'cash_on_delivery'): Order
    {
        if ($this->variations === []) {
            $this->fixtures();
        }

        $cart = Cart::forGuest((string) Str::uuid(), new DateTimeImmutable('+10 days'));

        foreach ($lines as $key => $quantity) {
            app(CartLineAdder::class)->addLine($cart, $this->variations[$key], $quantity, null, null);
        }

        if ($code !== null) {
            $cart->applyPromotionCode($code);
            app(CartRepository::class)->save($cart);
        }

        $token = app(CartRepository::class)->findById($cart->id())?->sessionToken();

        $result = app(CheckoutOrchestrator::class)->place(new CheckoutInput(
            cartId: $cart->id(),
            email: 'guest@example.com',
            recipientFirstName: 'Guest', recipientLastName: 'Buyer',
            phone: '+359888000000',
            paymentMethod: $method,
            accountId: null,
            guestCartToken: $token,
            addressId: null,
            deliveryType: AddressDeliveryType::STREET_ADDRESS,
            country: 'BG',
            city: 'Sofia',
            addressLine1: 'Vitosha Blvd 1',
            shippingMethodId: $this->shippingMethodId(), quoteHandle: $this->lostShippingHandle(), expectedShippingMinor: 0,
        ), new DateTimeImmutable('2026-09-29 12:00:00'));

        return $result->order();
    }

    /** @return array<int, SaleLine> The order's current lines, read the way §4.4 defines them (test-side, from the raw tables). */
    private function currentLines(string $orderId): array
    {
        $txIds = [(string) OrderModel::findOrFail($orderId)->transaction_id];

        foreach (DB::table('order_events')->where('order_id', $orderId)->where('type', 'edited')
            ->whereNotNull('transaction_id')->orderBy('id')->pluck('transaction_id') as $id) {
            $txIds[] = (string) $id;
        }

        $out = [];

        foreach ($txIds as $txId) {
            foreach (app(TransactionRepository::class)->findByIdWithSaleLines($txId)->saleLines() as $line) {
                if ($line->type() !== SaleLineType::SALE) {
                    continue;
                }

                $away = (int) DB::table('operational_sales_sale_lines')
                    ->where('type', 'edit_reversal')->where('originating_sale_line_id', $line->id())->sum('quantity_returned');

                if ($line->quantity() - $away > 0) {
                    $out[] = $line;
                }
            }
        }

        return $out;
    }

    private function lineFor(string $orderId, string $key): SaleLine
    {
        foreach ($this->currentLines($orderId) as $line) {
            if ($line->priceableId() === $this->variations[$key]) {
                return $line;
            }
        }

        $this->fail("No current line for {$key}.");
    }

    /** @return array<string, array{int, int}> fixture key => [quantity, net minor], for the current lines. */
    private function state(string $orderId): array
    {
        $byVariation = array_flip($this->variations);
        $out = [];

        foreach ($this->currentLines($orderId) as $line) {
            $out[$byVariation[$line->priceableId()]] = [$line->quantity(), $line->netPaidAmount()->minorValue()];
        }

        ksort($out);

        return $out;
    }

    /** @return array{subtotal: int, discount: int, total: int, revision: int, code: ?string} */
    private function orderRow(string $orderId): array
    {
        $row = OrderModel::findOrFail($orderId);

        return [
            'subtotal' => (int) $row->subtotal_minor,
            'discount' => (int) $row->discount_minor,
            'total' => (int) $row->total_minor,
            'revision' => (int) $row->edit_revision,
            'code' => $row->applied_promotion_code,
        ];
    }

    private function stock(string $key): int
    {
        return app(StockLevelRepository::class)->findByVariationId($this->variations[$key])->quantity();
    }

    /** @param array<int, array<string, mixed>> $changes */
    private function edit(
        Order $order,
        array $changes,
        ?int $revision = null,
        ?OrderPromotionCodeChange $code = null,
        ?string $reason = null,
    ): void {
        app(OrderEditor::class)->apply(
            orderId: $order->id(),
            expectedRevision: $revision ?? (int) OrderModel::findOrFail($order->id())->edit_revision,
            lineChanges: $changes,
            promotionCode: $code ?? OrderPromotionCodeChange::unchanged(),
            editedBy: null,
            editedByName: null,
            reason: $reason,
            occurredAt: $this->at(),
        );
    }

    /** @return array<string, mixed> An "add" change for a fixture variation, priced by the real pricer. */
    private function addChange(string $key, int $quantity, int $discretionaryMinor = 0): array
    {
        $priced = app(CheckoutLinePricer::class)->priceLine($this->variations[$key], $quantity, 'EUR');

        return [
            'change' => 'add',
            'pricedLine' => [
                'variationId' => $priced->variationId(),
                'quantity' => $quantity,
                'regularUnitPrice' => $priced->regularUnitPrice(),
                'finalUnitPrice' => $priced->unitPrice(),
                'unitCost' => $priced->unitCost(),
                'productName' => $priced->productName(),
                'sku' => $priced->sku(),
                'promotionDiscountShare' => $this->money(0),
                'discretionaryDiscount' => $this->money($discretionaryMinor),
            ],
        ];
    }

    /** @return array<int, object> */
    private function payments(string $orderId): array
    {
        return DB::table('payments')->where('order_id', $orderId)->orderBy('id')->get()->all();
    }

    /** @return array<int, object> */
    private function events(string $orderId): array
    {
        return DB::table('order_events')->where('order_id', $orderId)->where('type', 'edited')->orderBy('id')->get()->all();
    }

    private function counts(): array
    {
        return [
            'transactions' => DB::table('operational_sales_transactions')->count(),
            'lines' => DB::table('operational_sales_sale_lines')->count(),
            'events' => DB::table('order_events')->count(),
            'payments' => DB::table('payments')->count(),
            'redemptions' => DB::table('promotion_redemptions')->count(),
        ];
    }

    // --- one happy path per E2 category ---------------------------------------

    public function test_adding_a_line(): void
    {
        $order = $this->place();
        $tx = DB::table('operational_sales_transactions')->count();

        $this->edit($order, [$this->addChange('C', 1)], reason: 'customer asked for one more');

        $this->assertSame(['subtotal' => 4300, 'discount' => 0, 'total' => 4300, 'revision' => 1, 'code' => null], $this->orderRow($order->id()));
        $this->assertSame(['A' => [2, 2000], 'B' => [3, 1500], 'C' => [1, 800]], $this->state($order->id()));
        $this->assertSame(19, $this->stock('C'));
        $this->assertSame($tx + 1, DB::table('operational_sales_transactions')->count(), 'one edit = one new Transaction');

        $events = $this->events($order->id());
        $this->assertCount(1, $events);
        $this->assertNull($events[0]->from_status);
        $this->assertNull($events[0]->to_status);
        $this->assertSame('customer asked for one more', $events[0]->reason);
        $this->assertNotNull($events[0]->transaction_id);
        $this->assertSame((string) $events[0]->transaction_id, (string) DB::table('operational_sales_transactions')->max('id'));
    }

    /** SEC-5e (F-006): the service prices an added line itself; what the caller carried for price, cost, name and sku is replaced. */
    public function test_an_added_line_is_priced_by_the_service_whatever_the_caller_carried(): void
    {
        $order = $this->place();
        $change = $this->addChange('C', 1);
        $change['pricedLine']['regularUnitPrice'] = $this->money(1);
        $change['pricedLine']['finalUnitPrice'] = $this->money(1);
        $change['pricedLine']['unitCost'] = $this->money(1);
        $change['pricedLine']['productName'] = 'Something else';
        $change['pricedLine']['sku'] = 'FORGED';

        $this->edit($order, [$change]);

        $this->assertSame(['subtotal' => 4300, 'discount' => 0, 'total' => 4300, 'revision' => 1, 'code' => null], $this->orderRow($order->id()));
        $this->assertSame(['A' => [2, 2000], 'B' => [3, 1500], 'C' => [1, 800]], $this->state($order->id()));
        $this->assertSame(0, DB::table('operational_sales_sale_lines')->where('sku', 'FORGED')->count());
    }

    /** SEC-5e (F-006): a variation that cannot be sold now refuses the whole edit before anything is written. */
    public function test_an_added_variation_that_does_not_exist_refuses_the_edit_and_writes_nothing(): void
    {
        $order = $this->place();
        $before = $this->counts();
        $change = $this->addChange('C', 1);
        $change['pricedLine']['variationId'] = '999999999';

        try {
            $this->edit($order, [$change]);
            $this->fail('an unknown variation was added to an order.');
        } catch (\App\Services\Exceptions\OrderAddLineRefusedException) {
            // refused by the service itself
        }

        $this->assertSame($before, $this->counts());
        $this->assertSame(0, (int) $this->orderRow($order->id())['revision']);
    }

    public function test_removing_a_line(): void
    {
        $order = $this->place();

        $this->edit($order, [['change' => 'remove', 'originatingLine' => $this->lineFor($order->id(), 'B')]]);

        $this->assertSame(['subtotal' => 2000, 'discount' => 0, 'total' => 2000, 'revision' => 1, 'code' => null], $this->orderRow($order->id()));
        $this->assertSame(['A' => [2, 2000]], $this->state($order->id()));
        $this->assertSame(20, $this->stock('B'), 'the removed units went back on the shelf');
    }

    public function test_changing_a_quantity_up(): void
    {
        $order = $this->place();

        $this->edit($order, [['change' => 'change_quantity', 'originatingLine' => $this->lineFor($order->id(), 'A'), 'quantity' => 3]]);

        $this->assertSame(['subtotal' => 4500, 'discount' => 0, 'total' => 4500, 'revision' => 1, 'code' => null], $this->orderRow($order->id()));
        $this->assertSame(['A' => [3, 3000], 'B' => [3, 1500]], $this->state($order->id()));
        $this->assertSame(17, $this->stock('A'), '20 - 2 placed - 1 more');
    }

    public function test_changing_a_quantity_down(): void
    {
        $order = $this->place();

        $this->edit($order, [['change' => 'change_quantity', 'originatingLine' => $this->lineFor($order->id(), 'A'), 'quantity' => 1]]);

        $this->assertSame(['subtotal' => 2500, 'discount' => 0, 'total' => 2500, 'revision' => 1, 'code' => null], $this->orderRow($order->id()));
        $this->assertSame(['A' => [1, 1000], 'B' => [3, 1500]], $this->state($order->id()));
        $this->assertSame(19, $this->stock('A'));
    }

    public function test_giving_a_line_a_manual_discount(): void
    {
        $this->actingAsAdministrator(); // SEC-4b: a manual discount needs ORDER_DISCOUNT, checked inside the editor
        $order = $this->place();

        $this->edit($order, [[
            'change' => 'discount',
            'originatingLine' => $this->lineFor($order->id(), 'B'),
            'discretionaryDiscount' => $this->money(300),
        ]]);

        // The order's discount now carries the manual discount (CheckoutOrchestrator's own formula, extended — see OrderEditor's docblock).
        $this->assertSame(['subtotal' => 3500, 'discount' => 300, 'total' => 3200, 'revision' => 1, 'code' => null], $this->orderRow($order->id()));
        $this->assertSame(['A' => [2, 2000], 'B' => [3, 1200]], $this->state($order->id()));
        $this->assertSame(20 - 3, $this->stock('B'), 'a discount-only edit touches no stock');
    }

    public function test_a_second_edit_sees_the_first_edits_lines_as_current(): void
    {
        $order = $this->place();

        $this->edit($order, [['change' => 'change_quantity', 'originatingLine' => $this->lineFor($order->id(), 'A'), 'quantity' => 3]]);
        $this->edit($order, [$this->addChange('C', 2)]);

        $this->assertSame(['subtotal' => 6100, 'discount' => 0, 'total' => 6100, 'revision' => 2, 'code' => null], $this->orderRow($order->id()));
        $this->assertSame(['A' => [3, 3000], 'B' => [3, 1500], 'C' => [2, 1600]], $this->state($order->id()));
        $this->assertCount(2, $this->events($order->id()));
    }

    public function test_the_ledger_is_appended_never_rewritten(): void
    {
        $order = $this->place();
        $placement = DB::table('operational_sales_sale_lines')->orderBy('id')->get()->all();

        $this->edit($order, [['change' => 'change_quantity', 'originatingLine' => $this->lineFor($order->id(), 'A'), 'quantity' => 1]]);

        foreach ($placement as $row) {
            $this->assertEquals($row, DB::table('operational_sales_sale_lines')->where('id', $row->id)->first(), 'a placement line is never touched');
        }

        $this->assertSame(1, DB::table('operational_sales_sale_lines')->where('type', 'edit_reversal')->count());
    }

    // --- refusals: nothing written --------------------------------------------

    public function test_a_stale_revision_is_refused_before_anything_runs(): void
    {
        $order = $this->place();
        $fired = 0;
        Hook::action('order.edited', function () use (&$fired): void {
            $fired++;
        });

        $lineA = $this->lineFor($order->id(), 'A');
        $this->edit($order, [['change' => 'change_quantity', 'originatingLine' => $lineA, 'quantity' => 3]], revision: 0);

        $before = $this->counts();
        $stockBefore = [$this->stock('A'), $this->stock('C')];

        try {
            // The "second operator": still holding revision 0.
            $this->edit($order, [$this->addChange('C', 1)], revision: 0);
            $this->fail('A stale edit must be refused.');
        } catch (StaleOrderEditException $e) {
            $this->assertSame(0, $e->expectedRevision());
            $this->assertSame(1, $e->actualRevision());
            $this->assertSame($order->id(), $e->orderId());
        }

        $this->assertSame($before, $this->counts());
        $this->assertSame($stockBefore, [$this->stock('A'), $this->stock('C')]);
        $this->assertSame(1, $this->orderRow($order->id())['revision']);
        $this->assertSame(1, $fired, 'the hook fired for the first edit only');
    }

    public function test_the_revision_is_checked_before_the_status(): void
    {
        $order = $this->place();
        DB::table('orders')->where('id', $order->id())->update(['status' => 'shipped']);

        $this->expectException(StaleOrderEditException::class);

        $this->edit($order, [$this->addChange('C', 1)], revision: 7);
    }

    /** @return array<string, array{string}> */
    public static function nonEditableStatuses(): array
    {
        return ['shipped' => ['shipped'], 'delivered' => ['delivered'], 'cancelled' => ['cancelled'], 'refunded' => ['refunded']];
    }

    #[DataProvider('nonEditableStatuses')]
    public function test_a_non_editable_status_is_refused_and_nothing_is_written(string $status): void
    {
        $order = $this->place();
        DB::table('orders')->where('id', $order->id())->update(['status' => $status]);
        $before = $this->counts();
        $stockBefore = $this->stock('C');

        try {
            $this->edit($order, [$this->addChange('C', 1)]);
            $this->fail('An order that is not placed/confirmed must not be editable.');
        } catch (OrderNotEditableException $e) {
            $this->assertSame(OrderStatus::from($status), $e->status());
            $this->assertFalse($e->isBecauseOfSettledPayment());
        }

        $this->assertSame($before, $this->counts());
        $this->assertSame($stockBefore, $this->stock('C'));
        $this->assertSame(0, $this->orderRow($order->id())['revision']);
    }

    public function test_a_confirmed_order_is_editable(): void
    {
        $order = $this->place();
        DB::table('orders')->where('id', $order->id())->update(['status' => 'confirmed']);

        $this->edit($order, [$this->addChange('C', 1)]);

        $this->assertSame(1, $this->orderRow($order->id())['revision']);
    }

    public function test_a_settled_payment_refuses_the_whole_edit(): void
    {
        $order = $this->place();
        $paymentId = $this->payments($order->id())[0]->id;
        app(OrderPaymentConfirmer::class)->confirm((string) $paymentId, $this->at());

        $this->assertTrue(app(PaymentRepository::class)->findById((string) $paymentId)->isSettled(), 'a real settled payment, via the real confirmation service');

        $before = $this->counts();

        try {
            $this->edit($order, [$this->addChange('C', 1)]);
            $this->fail('A settled payment must refuse the edit.');
        } catch (OrderNotEditableException $e) {
            $this->assertTrue($e->isBecauseOfSettledPayment());
            $this->assertSame(OrderStatus::PLACED, $e->status());
        }

        $this->assertSame($before, $this->counts());
        $this->assertSame(20, $this->stock('C'));
    }

    public function test_an_unknown_or_empty_order_id_is_refused(): void
    {
        $this->place();

        foreach (['', '999999'] as $id) {
            try {
                app(OrderEditor::class)->apply($id, 0, [], OrderPromotionCodeChange::unchanged(), null, null, null, $this->at());
                $this->fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // --- promotions ------------------------------------------------------------

    public function test_a_kept_valid_code_recomputes_its_discount_on_the_new_lines(): void
    {
        $promotion = $this->promotion('TEN', 1000);
        $order = $this->place(['A' => 2, 'B' => 3], 'TEN');
        $this->assertSame(['subtotal' => 3500, 'discount' => 350, 'total' => 3150, 'revision' => 0, 'code' => 'ten'], $this->orderRow($order->id()));

        $lineB = $this->lineFor($order->id(), 'B');
        $redemptions = DB::table('promotion_redemptions')->count();

        $this->edit($order, [['change' => 'change_quantity', 'originatingLine' => $this->lineFor($order->id(), 'A'), 'quantity' => 3]]);

        $this->assertSame(['subtotal' => 4500, 'discount' => 450, 'total' => 4050, 'revision' => 1, 'code' => 'ten'], $this->orderRow($order->id()));
        $this->assertSame(['A' => [3, 2700], 'B' => [3, 1350]], $this->state($order->id()));
        $this->assertSame($lineB->id(), $this->lineFor($order->id(), 'B')->id(), 'B\'s share did not move, so B was not rewritten');
        $this->assertSame($redemptions, DB::table('promotion_redemptions')->count(), 'a kept code is not redeemed again');
        $this->assertNull(app(PromotionRedemptionRepository::class)->findByOrderId($order->id())->releasedAt());
        $this->assertSame(1, app(PromotionRedemptionRepository::class)->countForPromotion($promotion->id()));
    }

    public function test_a_fixed_amount_code_is_reallocated_across_every_line(): void
    {
        $promotion = Promotion::create(
            code: 'FIVE',
            discountType: PromotionDiscountType::FIXED_AMOUNT,
            discountAmount: $this->money(500),
        );
        app(PromotionRepository::class)->save($promotion);
        $order = $this->place(['A' => 2, 'B' => 3], 'FIVE');

        // Removing B leaves A alone: the whole 5.00 now sits on A, so A must be re-written even though it was not named.
        $this->edit($order, [['change' => 'remove', 'originatingLine' => $this->lineFor($order->id(), 'B')]]);

        $this->assertSame(['subtotal' => 2000, 'discount' => 500, 'total' => 1500, 'revision' => 1, 'code' => 'five'], $this->orderRow($order->id()));
        $this->assertSame(['A' => [2, 1500]], $this->state($order->id()));
    }

    /**
     * VAL-1 point 5 (owner decision; it REPLACES the earlier "an edit that invalidates the kept code is refused"): the minimum spend of a
     * code the order already carries IS still checked, and an edit that takes the order below it REMOVES the discount — the code leaves
     * the order and its redemption is released. keptCodeRemovedByEdit() answers it first, for the dialog's line before saving.
     */
    public function test_an_edit_below_the_kept_codes_minimum_spend_removes_its_discount(): void
    {
        $promotion = $this->promotion('MIN30', 1000, minimumSpendMinor: 3000);
        $order = $this->place(['A' => 2, 'B' => 3], 'MIN30');
        $changes = [['change' => 'remove', 'originatingLine' => $this->lineFor($order->id(), 'B')]];

        $removed = app(OrderEditor::class)->keptCodeRemovedByEdit($order->id(), $changes, OrderPromotionCodeChange::unchanged());
        $this->assertSame('min30', $removed['code'] ?? null, 'the dialog is told before saving');
        $this->assertSame('minimum', $removed['limit']);
        $this->assertSame(3000, $removed['amount']->minorValue());
        $this->assertSame(1, app(PromotionRedemptionRepository::class)->countForPromotion($promotion->id()), 'asking writes nothing');

        $this->edit($order, $changes);

        $this->assertSame(['subtotal' => 2000, 'discount' => 0, 'total' => 2000, 'revision' => 1, 'code' => null], $this->orderRow($order->id()));
        $this->assertSame(['A' => [2, 2000]], $this->state($order->id()), 'no share of the removed discount is left on the line');
        $this->assertSame(0, app(PromotionRedemptionRepository::class)->countForPromotion($promotion->id()), 'the redemption was released');
        $this->assertSame(2000, (int) $this->payments($order->id())[1]->amount_minor, 'the payment followed the new total');
    }

    public function test_an_edit_that_stays_above_the_kept_codes_minimum_spend_keeps_it(): void
    {
        $this->promotion('MIN30', 1000, minimumSpendMinor: 3000);
        $order = $this->place(['A' => 2, 'B' => 3], 'MIN30');
        $changes = [$this->addChange('C', 1)];

        $this->assertNull(app(OrderEditor::class)->keptCodeRemovedByEdit($order->id(), $changes, OrderPromotionCodeChange::unchanged()));

        $this->edit($order, $changes);
        $this->assertSame('min30', $this->orderRow($order->id())['code']);
        $this->assertSame(430, $this->orderRow($order->id())['discount']);
    }

    /**
     * VAL-1.1 point 2 (owner decision): the maximum spend works like the minimum — an edit that takes the order ABOVE the kept code's
     * maximum removes its discount (code off the order, redemption released), and keptCodeRemovedByEdit() says so first.
     */
    public function test_an_edit_above_the_kept_codes_maximum_spend_removes_its_discount(): void
    {
        $promotion = $this->promotion('MAX40', 1000, maximumSpendMinor: 4000);
        $order = $this->place(['A' => 2, 'B' => 3], 'MAX40');
        $changes = [$this->addChange('C', 1)];

        $removed = app(OrderEditor::class)->keptCodeRemovedByEdit($order->id(), $changes, OrderPromotionCodeChange::unchanged());
        $this->assertSame(['code' => 'max40', 'limit' => 'maximum', 'amount' => 4000], $removed === null ? null : ['code' => $removed['code'], 'limit' => $removed['limit'], 'amount' => $removed['amount']->minorValue()], 'the dialog is told before saving');
        $this->assertSame(1, app(PromotionRedemptionRepository::class)->countForPromotion($promotion->id()), 'asking writes nothing');

        $this->edit($order, $changes);

        $this->assertSame(['subtotal' => 4300, 'discount' => 0, 'total' => 4300, 'revision' => 1, 'code' => null], $this->orderRow($order->id()));
        $this->assertSame(0, app(PromotionRedemptionRepository::class)->countForPromotion($promotion->id()), 'the redemption was released');
    }

    public function test_an_edit_that_stays_below_the_kept_codes_maximum_spend_keeps_it(): void
    {
        $this->promotion('MAX40', 1000, maximumSpendMinor: 4000);
        $order = $this->place(['A' => 2, 'B' => 3], 'MAX40');
        $changes = [['change' => 'remove', 'originatingLine' => $this->lineFor($order->id(), 'B')]];

        $this->assertNull(app(OrderEditor::class)->keptCodeRemovedByEdit($order->id(), $changes, OrderPromotionCodeChange::unchanged()));

        $this->edit($order, $changes);
        $this->assertSame(['subtotal' => 2000, 'discount' => 200, 'total' => 1800, 'revision' => 1, 'code' => 'max40'], $this->orderRow($order->id()));
    }

    /** VAL-1.1 point 2 (owner decision): a code the order already carries is not refused for being inactive now — like its dates. */
    public function test_a_kept_code_that_was_deactivated_since_placement_still_applies_to_the_edited_lines(): void
    {
        $this->promotion('PAUSED', 1000);
        $order = $this->place(['A' => 2, 'B' => 3], 'PAUSED');

        DB::table('promotions')->where('code', 'paused')->update(['status' => 'inactive']);
        $this->edit($order, [['change' => 'remove', 'originatingLine' => $this->lineFor($order->id(), 'B')]]);

        $this->assertSame(['subtotal' => 2000, 'discount' => 200, 'total' => 1800, 'revision' => 1, 'code' => 'paused'], $this->orderRow($order->id()));
    }

    /** VAL-1 point 5 (owner decision): a code the order already carries is not re-checked for its dates — it was valid at placement. */
    public function test_a_kept_code_that_expired_or_is_not_yet_valid_since_placement_still_applies_to_the_edited_lines(): void
    {
        $this->promotion('LATE', 1000);
        $order = $this->place(['A' => 2, 'B' => 3], 'LATE');

        DB::table('promotions')->where('code', 'late')->update(['valid_until' => '2020-01-01 00:00:00']);
        $this->edit($order, [['change' => 'remove', 'originatingLine' => $this->lineFor($order->id(), 'B')]]);
        $this->assertSame(['subtotal' => 2000, 'discount' => 200, 'total' => 1800, 'revision' => 1, 'code' => 'late'], $this->orderRow($order->id()));

        DB::table('promotions')->where('code', 'late')->update(['valid_until' => null, 'valid_from' => '2037-01-01 00:00:00']);
        $this->edit($order, [$this->addChange('C', 1)]);
        $this->assertSame(['subtotal' => 2800, 'discount' => 280, 'total' => 2520, 'revision' => 2, 'code' => 'late'], $this->orderRow($order->id()));
    }

    /** VAL-1 point 5: nor for its usage limits — this order's own use is the one a recount would find. */
    public function test_a_kept_code_whose_usage_limit_is_now_used_up_still_applies_to_the_edited_lines(): void
    {
        $promotion = Promotion::create(code: 'ONCE', discountType: PromotionDiscountType::PERCENTAGE, percentageBasisPoints: 1000, usageLimitTotal: 1, usageLimitPerCustomer: 1);
        app(PromotionRepository::class)->save($promotion);
        $order = $this->place(['A' => 2, 'B' => 3], 'ONCE');

        $this->edit($order, [['change' => 'remove', 'originatingLine' => $this->lineFor($order->id(), 'B')]]);

        $this->assertSame(['subtotal' => 2000, 'discount' => 200, 'total' => 1800, 'revision' => 1, 'code' => 'once'], $this->orderRow($order->id()));
        $this->assertSame(1, app(PromotionRedemptionRepository::class)->countForPromotion($promotion->id()));
    }

    /** VAL-1 point 5, VAL-1.1 point 2: a NEW code set in an edit is checked fully — dates, limits, being active, the maximum spend. */
    public function test_a_new_code_set_in_an_edit_is_checked_for_dates_and_limits(): void
    {
        $this->promotion('OFF', 1000);
        DB::table('promotions')->where('code', 'off')->update(['status' => 'inactive']);
        $this->promotion('MAX40', 1000, maximumSpendMinor: 4000);
        $expired = Promotion::create(code: 'GONE', discountType: PromotionDiscountType::PERCENTAGE, percentageBasisPoints: 1000, validUntil: new DateTimeImmutable('2020-01-01'));
        app(PromotionRepository::class)->save($expired);
        $usedUp = Promotion::create(code: 'TAKEN', discountType: PromotionDiscountType::PERCENTAGE, percentageBasisPoints: 1000, usageLimitTotal: 1);
        app(PromotionRepository::class)->save($usedUp);
        $this->place(['A' => 1], 'TAKEN');
        $order = $this->place();
        $before = $this->counts();

        foreach (['GONE' => 'expired', 'TAKEN' => 'usage_limit_reached', 'OFF' => 'inactive', 'MAX40' => 'maximum_spend_exceeded'] as $code => $reason) {
            try {
                $this->edit($order, [$this->addChange('C', 1)], code: OrderPromotionCodeChange::set($code));
                $this->fail("the new code {$code} was accepted");
            } catch (PromotionNoLongerValidException $e) {
                $this->assertSame($reason, $e->reason());
            }
        }

        $this->assertSame($before, $this->counts(), 'nothing written');
    }

    public function test_removing_a_code_releases_its_redemption_and_clears_the_discount(): void
    {
        $promotion = $this->promotion('TEN', 1000);
        $order = $this->place(['A' => 2, 'B' => 3], 'TEN');
        $this->assertSame(1, app(PromotionRedemptionRepository::class)->countForPromotion($promotion->id()));

        $this->edit($order, [], code: OrderPromotionCodeChange::removed());

        $this->assertSame(['subtotal' => 3500, 'discount' => 0, 'total' => 3500, 'revision' => 1, 'code' => null], $this->orderRow($order->id()));
        $this->assertSame(['A' => [2, 2000], 'B' => [3, 1500]], $this->state($order->id()), 'every line was re-written without its share');
        $this->assertSame(0, app(PromotionRedemptionRepository::class)->countForPromotion($promotion->id()));
        $redemption = app(PromotionRedemptionRepository::class)->findByOrderId($order->id());
        $this->assertTrue($redemption->isReleased());
        $this->assertSame(3500, (int) $this->payments($order->id())[1]->amount_minor, 'the payment followed the new total');
    }

    public function test_setting_a_new_code_validates_it_and_writes_a_new_redemption(): void
    {
        $promotion = $this->promotion('TEN', 1000);
        $order = $this->place();
        $this->assertSame(0, DB::table('promotion_redemptions')->count());

        $this->edit($order, [], code: OrderPromotionCodeChange::set('TEN'));

        $this->assertSame(['subtotal' => 3500, 'discount' => 350, 'total' => 3150, 'revision' => 1, 'code' => 'ten'], $this->orderRow($order->id()));
        $this->assertSame(1, app(PromotionRedemptionRepository::class)->countForPromotion($promotion->id()));
        $this->assertSame((string) $promotion->id(), app(PromotionRedemptionRepository::class)->findByOrderId($order->id())->promotionId());
        $this->assertSame(3150, (int) $this->payments($order->id())[1]->amount_minor);
    }

    public function test_replacing_a_code_releases_the_old_redemption_and_writes_a_new_one(): void
    {
        $ten = $this->promotion('TEN', 1000);
        $twenty = $this->promotion('TWENTY', 2000);
        $order = $this->place(['A' => 2, 'B' => 3], 'TEN');

        $this->edit($order, [], code: OrderPromotionCodeChange::set('TWENTY'));

        $this->assertSame(['subtotal' => 3500, 'discount' => 700, 'total' => 2800, 'revision' => 1, 'code' => 'twenty'], $this->orderRow($order->id()));
        $this->assertSame(0, app(PromotionRedemptionRepository::class)->countForPromotion($ten->id()));
        $this->assertSame(1, app(PromotionRedemptionRepository::class)->countForPromotion($twenty->id()));
        $this->assertSame(2, DB::table('promotion_redemptions')->where('order_id', $order->id())->count());

        // findByOrderId() answers with the LIVE redemption, so a later removal/cancel releases the right row.
        $live = app(PromotionRedemptionRepository::class)->findByOrderId($order->id());
        $this->assertSame((string) $twenty->id(), $live->promotionId());
        $this->assertFalse($live->isReleased());

        $this->edit($order, [], code: OrderPromotionCodeChange::removed());
        $this->assertSame(0, app(PromotionRedemptionRepository::class)->countForPromotion($twenty->id()), 'the second edit released the row that was actually live');
    }

    public function test_setting_an_unknown_code_is_refused(): void
    {
        $order = $this->place();
        $before = $this->counts();

        $this->expectException(PromotionNoLongerValidException::class);

        try {
            $this->edit($order, [$this->addChange('C', 1)], code: OrderPromotionCodeChange::set('NOPE'));
        } finally {
            $this->assertSame($before, $this->counts());
        }
    }

    public function test_setting_the_code_the_order_already_has_is_treated_as_unchanged(): void
    {
        $promotion = $this->promotion('TEN', 1000);
        $order = $this->place(['A' => 2, 'B' => 3], 'TEN');
        $redemption = app(PromotionRedemptionRepository::class)->findByOrderId($order->id());

        $this->edit($order, [], code: OrderPromotionCodeChange::set('TEN'));

        $this->assertSame(1, DB::table('promotion_redemptions')->count());
        $this->assertSame($redemption->id(), app(PromotionRedemptionRepository::class)->findByOrderId($order->id())->id());
        $this->assertSame(1, app(PromotionRedemptionRepository::class)->countForPromotion($promotion->id()));
    }

    public function test_an_edit_with_no_code_involved_touches_no_redemption_row(): void
    {
        $order = $this->place();

        $this->edit($order, [$this->addChange('C', 1)]);

        $this->assertSame(0, DB::table('promotion_redemptions')->count());
    }

    // --- money -------------------------------------------------------------------

    public function test_a_higher_total_voids_the_pending_payment_and_creates_a_new_one_for_the_higher_amount(): void
    {
        $order = $this->place();
        $this->assertSame(3500, (int) $this->payments($order->id())[0]->amount_minor);

        $this->edit($order, [$this->addChange('C', 1)]);

        $payments = $this->payments($order->id());
        $this->assertCount(2, $payments);
        $this->assertNotNull($payments[0]->voided_at);
        $this->assertSame(3500, (int) $payments[0]->amount_minor);
        $this->assertSame(4300, (int) $payments[1]->amount_minor);
        $this->assertNull($payments[1]->voided_at);
        $this->assertSame('pending', $payments[1]->status);
        $this->assertNotNull($payments[1]->attempted_at, 'the adapter really answered; attemptedAt is not left null');
        $this->assertSame('cash_on_delivery', $payments[1]->method);
    }

    public function test_a_lower_total_creates_a_new_payment_for_the_lower_amount(): void
    {
        $order = $this->place();

        $this->edit($order, [['change' => 'remove', 'originatingLine' => $this->lineFor($order->id(), 'B')]]);

        $payments = $this->payments($order->id());
        $this->assertCount(2, $payments);
        $this->assertNotNull($payments[0]->voided_at);
        $this->assertSame(2000, (int) $payments[1]->amount_minor);
        $this->assertNotNull($payments[1]->attempted_at);
        $this->assertSame(1, count(array_filter($payments, static fn (object $p): bool => $p->voided_at === null)), 'only one payment is ever current');
    }

    public function test_an_unchanged_total_touches_the_payments_table_not_at_all(): void
    {
        $order = $this->place();
        $paymentsBefore = $this->payments($order->id());

        // Remove B (15.00) and add D x1 (15.00): the lines change, the total does not.
        $this->edit($order, [
            ['change' => 'remove', 'originatingLine' => $this->lineFor($order->id(), 'B')],
            $this->addChange('D', 1),
        ]);

        $this->assertSame(['A' => [2, 2000], 'D' => [1, 1500]], $this->state($order->id()));
        $this->assertSame(3500, $this->orderRow($order->id())['total']);
        $this->assertEquals($paymentsBefore, $this->payments($order->id()), 'zero new rows, zero void, zero updated columns');
    }

    public function test_an_order_with_no_payment_at_all_is_editable_and_touches_no_payment(): void
    {
        $order = $this->place();
        DB::table('payments')->where('order_id', $order->id())->delete();

        $this->edit($order, [$this->addChange('C', 1)]);

        $this->assertSame(4300, $this->orderRow($order->id())['total']);
        $this->assertSame([], $this->payments($order->id()));
    }

    public function test_a_voided_payment_is_not_reissued(): void
    {
        $order = $this->place();
        DB::table('payments')->where('order_id', $order->id())->update(['voided_at' => $this->at()]);

        $this->edit($order, [$this->addChange('C', 1)]);

        $this->assertCount(1, $this->payments($order->id()));
    }

    // --- events, hook --------------------------------------------------------------

    public function test_the_hook_fires_exactly_once_after_the_commit_with_the_new_revision(): void
    {
        $order = $this->place();
        $calls = [];
        $levelAtHook = null;
        Hook::action('order.edited', function (Order $edited, int $revision) use (&$calls, &$levelAtHook): void {
            $calls[] = [$edited->id(), $revision, $edited->total()->minorValue()];
            $levelAtHook = DB::transactionLevel();
        });

        $levelBefore = DB::transactionLevel();
        $this->edit($order, [$this->addChange('C', 1)]);

        $this->assertSame([[$order->id(), 1, 4300]], $calls);
        $this->assertSame($levelBefore, $levelAtHook, 'fired outside the edit\'s own transaction');

        $this->edit($order, [$this->addChange('C', 1)]);
        $this->assertSame(2, $calls[1][1]);
        $this->assertCount(2, $calls);
    }

    public function test_the_hook_does_not_fire_for_a_refused_edit(): void
    {
        $order = $this->place();
        $fired = 0;
        Hook::action('order.edited', function () use (&$fired): void {
            $fired++;
        });
        DB::table('orders')->where('id', $order->id())->update(['status' => 'shipped']);

        try {
            $this->edit($order, [$this->addChange('C', 1)]);
        } catch (OrderNotEditableException) {
        }

        $this->assertSame(0, $fired);
    }

    // --- rollback --------------------------------------------------------------------

    public function test_a_failure_in_the_money_step_rolls_everything_back_together(): void
    {
        $this->promotion('TEN', 1000);
        $order = $this->place();
        $before = $this->counts();
        $orderBefore = $this->orderRow($order->id());
        $fired = 0;
        Hook::action('order.edited', function () use (&$fired): void {
            $fired++;
        });

        // From here on the adapter "dies" on charge(): the edit's LAST write step.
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
            // Lines + new code + a higher total, all in one edit.
            $this->edit(
                $order,
                [$this->addChange('C', 1)],
                code: OrderPromotionCodeChange::set('TEN'),
            );
            $this->fail('The simulated adapter failure must propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated failure in the money step.', $e->getMessage());
        }

        $this->assertSame($before, $this->counts(), 'no line, transaction, event, redemption or payment row survived');
        $this->assertSame($orderBefore, $this->orderRow($order->id()), 'totals, code and revision are back');
        $this->assertSame(20, $this->stock('C'), 'stock was rolled back');
        $this->assertNull($this->payments($order->id())[0]->voided_at, 'the original payment is not voided');
        $this->assertSame(0, $fired, 'no hook for a rolled-back edit');
    }

    // --- query count -----------------------------------------------------------------

    private function queries(callable $callback): int
    {
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        $callback();

        return $count;
    }

    private function representativeEdit(int $extraLines): int
    {
        $this->fixtures();
        $lines = ['A' => 2, 'B' => 3];

        for ($i = 0; $i < $extraLines; $i++) {
            $this->variation("X{$i}", '3.00');
            $lines["X{$i}"] = 1;
        }

        $this->promotion('TEN'.$extraLines, 1000);
        $order = $this->place($lines, 'TEN'.$extraLines);
        $currentA = $this->lineFor($order->id(), 'A');
        $currentB = $this->lineFor($order->id(), 'B');
        $revision = (int) OrderModel::findOrFail($order->id())->edit_revision;

        // 2 lines changed, the code kept.
        return $this->queries(fn () => $this->edit($order, [
            ['change' => 'change_quantity', 'originatingLine' => $currentA, 'quantity' => 3],
            ['change' => 'change_quantity', 'originatingLine' => $currentB, 'quantity' => 2],
        ], $revision));
    }

    public function test_the_query_count_is_bounded_and_does_not_grow_with_the_number_of_lines(): void
    {
        $small = $this->representativeEdit(0);

        // A second, independent order with 4 more lines in a fresh fixture set.
        $this->variations = [];
        $large = $this->representativeEdit(4);

        fwrite(STDERR, "\n[query-count] OrderEditor::apply() — 2 lines changed + code kept: 2-line order: {$small} queries, 6-line order: {$large} queries\n");

        // Bounded, not per-line: four extra lines add NOT ONE query (the reads are batched,
        // and the untouched lines' shares did not move, so none is rewritten).
        $this->assertSame($small, $large);
    }

    // --- shipping stage 2: an edit carries shipping through unchanged ----------------------

    /**
     * Checkout does not create a non-zero-shipping order yet (stage 4), so one
     * is built DIRECTLY: the placed order's row and its pending payment are
     * raised by the shipping amount together, exactly the state stage 4 will
     * write, and consistent with the orders_total_formula_check constraint.
     */
    private function withShipping(Order $order, int $shippingMinor, string $methodName = 'Доставка до адрес'): void
    {
        DB::table('orders')->where('id', $order->id())->update([
            'shipping_minor' => $shippingMinor,
            'shipping_method_name' => $methodName,
            'shipping_method_code' => 'home-delivery',
            'total_minor' => DB::raw('total_minor + '.$shippingMinor),
        ]);

        DB::table('payments')->where('order_id', $order->id())->update([
            'amount_minor' => DB::raw('amount_minor + '.$shippingMinor),
        ]);
    }

    public function test_an_edit_keeps_the_orders_shipping_and_reissues_the_pending_payment_for_the_total_with_shipping(): void
    {
        $order = $this->place();                       // A 2 x 10.00 + B 3 x 5.00 = 35.00
        $this->withShipping($order, 500);

        $this->assertSame(3500 + 500, (int) $this->payments($order->id())[0]->amount_minor);

        $this->edit($order, [['change' => 'change_quantity', 'originatingLine' => $this->lineFor($order->id(), 'A'), 'quantity' => 1]]);

        $row = DB::table('orders')->where('id', $order->id())->first();

        $this->assertSame(2500, (int) $row->subtotal_minor, 'goods: 10.00 + 15.00');
        $this->assertSame(500, (int) $row->shipping_minor, 'shipping is carried through, not re-priced');
        $this->assertSame('Доставка до адрес', $row->shipping_method_name);
        $this->assertSame('home-delivery', $row->shipping_method_code);
        $this->assertSame(3000, (int) $row->total_minor, 'goods 25.00 + shipping 5.00');

        $payments = $this->payments($order->id());
        $this->assertCount(2, $payments, 'the old pending payment was voided and a new one issued');
        $this->assertNotNull($payments[0]->voided_at);
        $this->assertSame(4000, (int) $payments[0]->amount_minor);
        $this->assertNull($payments[1]->voided_at);
        $this->assertSame(3000, (int) $payments[1]->amount_minor, 'reissued for the order total WITH shipping, not the goods total');
    }

    public function test_an_edit_that_changes_nothing_in_the_total_leaves_the_pending_payment_alone_when_shipping_is_present(): void
    {
        $order = $this->place();
        $this->withShipping($order, 500);

        // Lines swapped at the same price: the total (with shipping) is unchanged and the pending
        // payment already equals it. Compared against the GOODS total instead, it would look drifted and
        // be voided and reissued for no reason.
        $this->edit($order, [
            ['change' => 'remove', 'originatingLine' => $this->lineFor($order->id(), 'B')],
            $this->addChange('D', 1),
        ]);

        $payments = $this->payments($order->id());

        $this->assertCount(1, $payments, 'no payment was touched');
        $this->assertNull($payments[0]->voided_at);
        $this->assertSame(4000, (int) $payments[0]->amount_minor);
        $this->assertSame(4000, (int) DB::table('orders')->where('id', $order->id())->value('total_minor'));
    }

    public function test_the_goods_reconciliation_stays_goods_only_when_an_order_carries_shipping(): void
    {
        $order = $this->place();
        $this->withShipping($order, 500);

        // The editor's ledger check (subtotal - discount == sum of netPaid) would throw a
        // SaleLineOrderReconciliationException if it were compared against the total with shipping.
        $this->edit($order, [$this->addChange('C', 1)]);

        $row = DB::table('orders')->where('id', $order->id())->first();

        $this->assertSame(4300, (int) $row->subtotal_minor);
        $this->assertSame(4800, (int) $row->total_minor);
        $this->assertSame(['A' => [2, 2000], 'B' => [3, 1500], 'C' => [1, 800]], $this->state($order->id()), 'the ledger holds goods only; no shipping line');
    }
}
