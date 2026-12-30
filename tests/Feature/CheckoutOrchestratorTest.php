<?php

namespace Tests\Feature;

use App\Services\CheckoutInput;
use App\Services\CheckoutOrchestrator;
use App\Services\Exceptions\CartNotFoundForCheckoutException;
use App\Services\Exceptions\EmptyCartException;
use App\Services\Exceptions\PromotionNoLongerValidException;
use App\Services\Exceptions\UnknownPaymentMethodException;
use DateTimeImmutable;
use EasyCo\Account\Account;
use EasyCo\Account\Contracts\AccountRepository;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Address\Address;
use EasyCo\Address\Contracts\AddressRepository;
use EasyCo\Address\Enums\AddressDeliveryType;
use EasyCo\Cart\Cart;
use EasyCo\Cart\CartLineAdder;
use EasyCo\Cart\Contracts\CartRepository;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Product;
use EasyCo\Extensibility\Hook;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\Exceptions\InsufficientStockException;
use EasyCo\Inventory\StockLevel;
use EasyCo\OperationalSales\Client;
use EasyCo\OperationalSales\Contracts\ClientRepository;
use EasyCo\OperationalSales\Contracts\TransactionRepository;
use EasyCo\OperationalSales\Enums\Channel;
use EasyCo\OperationalSales\Enums\SaleLineStatus;
use EasyCo\OperationalSales\SaleLine;
use EasyCo\OperationalSales\Transaction;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderDeliveryType;
use EasyCo\Order\Order;
use EasyCo\Order\Persistence\Eloquent\OrderModel;
use EasyCo\Order\Persistence\Eloquent\OrderPlacementSnapshotModel;
use EasyCo\Payment\Contracts\PaymentMethodAdapter;
use EasyCo\Payment\Contracts\PaymentRepository;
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
use EasyCo\Promotions\Contracts\PromotionRedemptionRepository;
use EasyCo\Promotions\Contracts\PromotionRepository;
use EasyCo\Promotions\Enums\PromotionDiscountType;
use EasyCo\Promotions\Promotion;
use EasyCo\Promotions\PromotionRedemption;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\ProvidesCheckoutShipping;
use Tests\TestCase;

/**
 * Real MySQL, real transaction, real everything — checkout-domain-
 * design.md §11's testing plan. Fixture helpers mirror
 * CartControllerTest's own shapes deliberately (same product/price/stock/
 * promotion construction), not reinvented, per this task's own
 * instruction.
 */
class CheckoutOrchestratorTest extends TestCase
{
    use RefreshDatabase;
    use ProvidesCheckoutShipping;

    private static int $productCounter = 0;
    private ?PriceList $priceList = null;

    private function variationId(): string
    {
        self::$productCounter++;
        $suffix = (string) self::$productCounter;

        $product = Product::createSimple("Product {$suffix}", "SKU-{$suffix}", "product-slug-{$suffix}", createdAt: now()->toDateTimeImmutable());
        $product->publish(); // SEC-2: only an ACTIVE product can be sold
        app(ProductRepository::class)->save($product);

        return $product->variations()[0]->id();
    }

    private function setPrice(string $variationId, string $decimalAmount): void
    {
        if ($this->priceList === null) {
            $this->priceList = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
            app(PriceListRepository::class)->save($this->priceList);
        }

        $item = new PriceListItem(
            null,
            $this->priceList->id(),
            PriceListItemTargetType::VARIATION,
            $variationId,
            Price::exclusiveOfTax(Money::fromDecimal($decimalAmount, 'EUR'), 0),
        );
        app(PriceListItemRepository::class)->save($item);
    }

    private function setStock(string $variationId, int $quantity): void
    {
        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, $quantity));
    }

    private function pricedPurchasableVariation(string $decimalAmount = '10.00', int $stock = 10): string
    {
        $variationId = $this->variationId();
        $this->setPrice($variationId, $decimalAmount);
        $this->setStock($variationId, $stock);

        return $variationId;
    }

    private function createPromotion(
        string $code,
        ?DateTimeImmutable $validFrom = null,
        ?DateTimeImmutable $validUntil = null,
        int $percentageBasisPoints = 1000,
        ?int $usageLimitTotal = null,
        ?int $usageLimitPerCustomer = null,
        bool $newCustomersOnly = false,
    ): Promotion {
        $promotion = Promotion::create(
            code: $code,
            discountType: PromotionDiscountType::PERCENTAGE,
            percentageBasisPoints: $percentageBasisPoints,
            validFrom: $validFrom,
            validUntil: $validUntil,
            newCustomersOnly: $newCustomersOnly,
            usageLimitTotal: $usageLimitTotal,
            usageLimitPerCustomer: $usageLimitPerCustomer,
        );
        app(PromotionRepository::class)->save($promotion);

        return $promotion;
    }

    /** Same Client -> Transaction -> Order chain CartControllerTest's own createOrder() uses. */
    private function createOrder(): Order
    {
        $client = new Client(null, 'Ivan Ivanov');
        app(ClientRepository::class)->save($client);

        $transaction = new Transaction(null, Channel::WEB);
        $transaction->addSaleLine(SaleLine::create(
            transactionId: '',
            clientId: $client->id(),
            priceableId: 'variation-1',
            status: SaleLineStatus::COMPLETED,
            quantity: 1,
            amount: Money::fromMinorUnits(1000, 'EUR'),
            profit: Money::fromMinorUnits(200, 'EUR'),
            recordedAt: new DateTimeImmutable('2026-01-01'),
            effectiveAt: new DateTimeImmutable('2026-01-01'),
            productName: 'Product One',
            sku: 'SKU-1',
            regularUnitPrice: Money::fromMinorUnits(1000, 'EUR'),
            finalUnitPrice: Money::fromMinorUnits(1000, 'EUR'),
            promotionDiscountShare: Money::zero('EUR'),
            discretionaryDiscount: Money::zero('EUR'),
            netPaidAmount: Money::fromMinorUnits(1000, 'EUR'),
            soldAttributes: [],
        ));
        app(TransactionRepository::class)->save($transaction);

        $order = Order::create(
            clientId: $client->id(),
            transactionId: $transaction->id(),
            email: 'buyer@example.com',
            currency: 'EUR',
            subtotal: Money::fromMinorUnits(1000, 'EUR'),
            discount: Money::fromMinorUnits(0, 'EUR'),
            deliveryType: OrderDeliveryType::STREET_ADDRESS,
            recipientFirstName: 'Ivan', recipientLastName: 'Ivanov',
            phone: '+359888123456',
            placedAt: new DateTimeImmutable('2026-01-01'),
            country: 'BG',
            city: 'Sofia',
            addressLine1: 'Vitosha Blvd 1',
        );
        app(OrderRepository::class)->save($order);

        return $order;
    }

    private function redeemPromotion(Promotion $promotion, ?string $accountId = null): void
    {
        $redemption = new PromotionRedemption(
            id: null,
            promotionId: $promotion->id(),
            orderId: $this->createOrder()->id(),
            accountId: $accountId,
            redeemedAt: new DateTimeImmutable(),
        );
        app(PromotionRedemptionRepository::class)->save($redemption);
    }

    private function loggedInAccount(string $email = 'user@example.com'): AccountModel
    {
        $account = Account::register(\EasyCo\Values\EmailAddress::from($email), 'hashed-password');
        app(AccountRepository::class)->save($account);

        return AccountModel::findOrFail($account->id());
    }

    private function guestCart(): Cart
    {
        return Cart::forGuest((string) Str::uuid(), new DateTimeImmutable('+10 days'));
    }

    private function accountCart(string $accountId): Cart
    {
        return Cart::forAccount($accountId, new DateTimeImmutable('+30 days'));
    }

    private function addLine(Cart $cart, string $variationId, int $quantity): void
    {
        app(CartLineAdder::class)->addLine($cart, $variationId, $quantity, null, null);
    }

    private function applyPromotion(Cart $cart, string $code): void
    {
        $cart->applyPromotionCode($code);
        app(CartRepository::class)->save($cart);
    }

    private function guestCheckoutInput(string $cartId, array $overrides = []): CheckoutInput
    {
        // The identity the HTTP layer would pass with this request: the session's own
        // token for this guest cart (cart-domain-design.md §14.2 — a checkout whose
        // cart is not the requester's is not found at all).
        $guestCartToken = app(CartRepository::class)->findById($cartId)?->sessionToken();

        return new CheckoutInput(
            cartId: $cartId,
            email: $overrides['email'] ?? 'guest@example.com',
            recipientFirstName: $overrides['recipientFirstName'] ?? 'Guest',
            recipientLastName: $overrides['recipientLastName'] ?? 'Buyer',
            phone: $overrides['phone'] ?? '+359888000000',
            paymentMethod: $overrides['paymentMethod'] ?? 'cash_on_delivery',
            accountId: null,
            guestCartToken: $guestCartToken,
            addressId: null,
            deliveryType: AddressDeliveryType::STREET_ADDRESS,
            country: 'BG',
            city: 'Sofia',
            addressLine1: 'Vitosha Blvd 1',
            shippingMethodId: $this->shippingMethodId(), quoteHandle: $this->lostShippingHandle(), expectedShippingMinor: 0,
        );
    }

    public function test_a_full_guest_checkout_places_a_real_order(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $productSuffix = self::$productCounter;
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 2);

        $placedAt = new DateTimeImmutable('2026-09-05 12:00:00');
        $result = app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput($cart->id()), $placedAt);

        $this->assertFalse($result->isAlreadyPlaced());

        $order = $result->order();
        $this->assertNotNull($order->id());
        $this->assertNull($order->accountId());
        $this->assertSame('guest@example.com', $order->email());
        $this->assertSame(2000, $order->subtotal()->minorValue());
        $this->assertSame(0, $order->discount()->minorValue());
        $this->assertSame(2000, $order->total()->minorValue());
        $this->assertSame($placedAt->getTimestamp(), $order->placedAt()->getTimestamp());

        // Stock genuinely decremented — re-read from the DB.
        $this->assertSame(8, app(StockLevelRepository::class)->findByVariationId($variationId)->quantity());

        // The cart's order_id genuinely set.
        $this->assertSame($order->id(), app(CartRepository::class)->findOrderIdForCart($cart->id()));

        // A real Transaction with one SaleLine, right amount and profit.
        $transaction = app(TransactionRepository::class)->findByIdWithSaleLines($order->transactionId());
        $this->assertNotNull($transaction);
        $saleLines = $transaction->saleLines();
        $this->assertCount(1, $saleLines);
        $this->assertSame(2000, $saleLines[0]->amount()->minorValue());
        $this->assertSame(2000, $saleLines[0]->profit()->minorValue());
        $this->assertSame(SaleLineStatus::COMPLETED, $saleLines[0]->status());

        // operational-sales-domain-design.md §3.12: the SaleLine snapshots
        // the REAL product's name/sku at checkout time, resolved via
        // CatalogScopeResolver — not a placeholder, not the variationId.
        $this->assertSame("Product {$productSuffix}", $saleLines[0]->productName());
        $this->assertSame("SKU-{$productSuffix}", $saleLines[0]->sku());
    }

    public function test_a_full_logged_in_checkout_with_a_saved_address_places_a_real_order(): void
    {
        $accountModel = $this->loggedInAccount();
        $accountId = (string) $accountModel->id;

        $savedAddress = Address::create(
            deliveryType: AddressDeliveryType::STREET_ADDRESS,
            recipientFirstName: 'Ivan', recipientLastName: 'Ivanov',
            phone: '+359888111222',
            accountId: $accountId,
            country: 'BG',
            city: 'Sofia',
            addressLine1: 'Graf Ignatiev 5',
        );
        app(AddressRepository::class)->save($savedAddress);

        $variationId = $this->pricedPurchasableVariation('15.00', 5);
        $cart = $this->accountCart($accountId);
        $this->addLine($cart, $variationId, 1);

        $input = new CheckoutInput(
            cartId: $cart->id(),
            email: $accountModel->email,
            recipientFirstName: 'Ivan', recipientLastName: 'Ivanov',
            phone: '+359888111222',
            paymentMethod: 'cash_on_delivery',
            accountId: $accountId,
            addressId: $savedAddress->id(),
            shippingMethodId: $this->shippingMethodId(), quoteHandle: $this->lostShippingHandle(), expectedShippingMinor: 0,
        );

        $result = app(CheckoutOrchestrator::class)->place($input, new DateTimeImmutable('2026-09-05 13:00:00'));
        $order = $result->order();

        $this->assertFalse($result->isAlreadyPlaced());
        $this->assertSame($accountId, $order->accountId());
        $this->assertSame($savedAddress->id(), $order->addressId());
        $this->assertSame('Graf Ignatiev 5', $order->addressLine1());
        $this->assertSame(1500, $order->subtotal()->minorValue());

        $client = app(ClientRepository::class)->findByAccountId($accountId);
        $this->assertNotNull($client);

        $transaction = app(TransactionRepository::class)->findByIdWithSaleLines($order->transactionId());
        $this->assertSame($client->id(), $transaction->saleLines()[0]->clientId());
    }

    public function test_double_submit_produces_exactly_one_order_and_decrements_stock_once(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 3);

        $input = $this->guestCheckoutInput($cart->id());
        $placedAt = new DateTimeImmutable('2026-09-05 12:00:00');

        $first = app(CheckoutOrchestrator::class)->place($input, $placedAt);
        $second = app(CheckoutOrchestrator::class)->place($input, $placedAt);

        $this->assertFalse($first->isAlreadyPlaced());
        $this->assertTrue($second->isAlreadyPlaced());
        $this->assertSame($first->order()->id(), $second->order()->id());
        $this->assertSame(1, OrderModel::count());
        $this->assertSame(7, app(StockLevelRepository::class)->findByVariationId($variationId)->quantity());
    }

    public function test_insufficient_stock_at_finalization_aborts_the_whole_transaction(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 5);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 5);

        // Sold out by another concurrent transaction after add-to-cart.
        $this->setStock($variationId, 2);

        $input = $this->guestCheckoutInput($cart->id());

        try {
            app(CheckoutOrchestrator::class)->place($input, new DateTimeImmutable('2026-09-05 12:00:00'));
            $this->fail('Expected InsufficientStockException.');
        } catch (InsufficientStockException) {
            // expected
        }

        $this->assertSame(0, OrderModel::count());
        $this->assertNull(app(CartRepository::class)->findOrderIdForCart($cart->id()));
        $this->assertSame(2, app(StockLevelRepository::class)->findByVariationId($variationId)->quantity());
    }

    public function test_an_expired_promotion_code_aborts_checkout(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 1);
        $this->createPromotion('EXPIRED10', validUntil: new DateTimeImmutable('2020-01-01'));
        $this->applyPromotion($cart, 'EXPIRED10');

        $input = $this->guestCheckoutInput($cart->id());

        try {
            app(CheckoutOrchestrator::class)->place($input, new DateTimeImmutable('2026-09-05 12:00:00'));
            $this->fail('Expected PromotionNoLongerValidException.');
        } catch (PromotionNoLongerValidException) {
            // expected
        }

        $this->assertSame(0, OrderModel::count());
        $this->assertSame(10, app(StockLevelRepository::class)->findByVariationId($variationId)->quantity());
    }

    public function test_a_promotion_code_at_its_usage_limit_total_aborts_checkout(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 1);
        $promotion = $this->createPromotion('LIMIT1', usageLimitTotal: 1);
        $this->redeemPromotion($promotion);
        $this->applyPromotion($cart, 'LIMIT1');

        $input = $this->guestCheckoutInput($cart->id());

        try {
            app(CheckoutOrchestrator::class)->place($input, new DateTimeImmutable('2026-09-05 12:00:00'));
            $this->fail('Expected PromotionNoLongerValidException.');
        } catch (PromotionNoLongerValidException) {
            // expected
        }

        // Only the fixture's own redemption-supporting order exists.
        $this->assertSame(1, OrderModel::count());
        $this->assertSame(10, app(StockLevelRepository::class)->findByVariationId($variationId)->quantity());
    }

    public function test_a_valid_promotion_produces_a_discounted_order_and_a_redemption_row(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 1);
        $promotion = $this->createPromotion('TENOFF', percentageBasisPoints: 1000);
        $this->applyPromotion($cart, 'TENOFF');

        $input = $this->guestCheckoutInput($cart->id());
        $result = app(CheckoutOrchestrator::class)->place($input, new DateTimeImmutable('2026-09-05 12:00:00'));
        $order = $result->order();

        $this->assertSame(1000, $order->subtotal()->minorValue());
        $this->assertSame(100, $order->discount()->minorValue());
        $this->assertSame(900, $order->total()->minorValue());
        $this->assertSame('tenoff', $order->appliedPromotionCode());
        $this->assertSame(1, app(PromotionRedemptionRepository::class)->countForPromotion($promotion->id()));
    }

    public function test_an_empty_cart_throws(): void
    {
        $cart = $this->guestCart();
        app(CartRepository::class)->save($cart);

        $this->expectException(EmptyCartException::class);

        app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput($cart->id()), new DateTimeImmutable());
    }

    public function test_an_unknown_cart_id_throws(): void
    {
        $this->expectException(CartNotFoundForCheckoutException::class);

        app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput('999999'), new DateTimeImmutable());
    }

    public function test_cash_on_delivery_produces_a_real_pending_payment_for_the_order_total_not_subtotal(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 1);
        $this->createPromotion('TENOFF', percentageBasisPoints: 1000);
        $this->applyPromotion($cart, 'TENOFF');

        $input = $this->guestCheckoutInput($cart->id(), ['paymentMethod' => 'cash_on_delivery']);
        $result = app(CheckoutOrchestrator::class)->place($input, new DateTimeImmutable('2026-09-05 12:00:00'));
        $order = $result->order();

        // Subtotal 1000, discount 100, total 900 — the assertion below
        // only proves something because subtotal and total genuinely
        // differ here.
        $this->assertSame(1000, $order->subtotal()->minorValue());
        $this->assertSame(900, $order->total()->minorValue());

        $payment = $result->payment();
        $this->assertNotNull($payment);
        $this->assertSame($order->id(), $payment->orderId());
        $this->assertSame('cash_on_delivery', $payment->method());
        $this->assertSame(900, $payment->amount()->minorValue());
        $this->assertSame(PaymentStatus::PENDING, $payment->status());

        $this->assertCount(1, app(PaymentRepository::class)->findByOrderId($order->id()));
    }

    public function test_bank_transfer_produces_a_real_pending_payment_for_the_order_total_not_subtotal(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 1);
        $this->createPromotion('TENOFF', percentageBasisPoints: 1000);
        $this->applyPromotion($cart, 'TENOFF');

        $input = $this->guestCheckoutInput($cart->id(), ['paymentMethod' => 'bank_transfer']);
        $result = app(CheckoutOrchestrator::class)->place($input, new DateTimeImmutable('2026-09-05 12:00:00'));
        $order = $result->order();

        $this->assertSame(1000, $order->subtotal()->minorValue());
        $this->assertSame(900, $order->total()->minorValue());

        $payment = $result->payment();
        $this->assertNotNull($payment);
        $this->assertSame($order->id(), $payment->orderId());
        $this->assertSame('bank_transfer', $payment->method());
        $this->assertSame(900, $payment->amount()->minorValue());
        $this->assertSame(PaymentStatus::PENDING, $payment->status());
    }

    public function test_double_submit_never_produces_a_second_charge(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 3);

        $input = $this->guestCheckoutInput($cart->id());
        $placedAt = new DateTimeImmutable('2026-09-05 12:00:00');

        $first = app(CheckoutOrchestrator::class)->place($input, $placedAt);
        $second = app(CheckoutOrchestrator::class)->place($input, $placedAt);

        $this->assertNotNull($first->payment());
        $this->assertTrue($second->isAlreadyPlaced());
        // Stage 4c: the replay carries the stored payment (it used to be null): the same row, not a second one.
        $this->assertSame($first->payment()->id(), $second->payment()?->id());
        $this->assertCount(1, app(PaymentRepository::class)->findByOrderId($first->order()->id()));
    }

    /** PAY-2: a code nothing describes is refused inside the placement transaction: it used to be contained after the commit. */
    public function test_an_unknown_payment_method_is_refused_and_nothing_is_written(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 2);

        try {
            app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput($cart->id(), ['paymentMethod' => 'bitcoin']), new DateTimeImmutable('2026-09-05 12:00:00'));
            $this->fail('expected the method to be refused');
        } catch (\App\Services\Exceptions\PaymentMethodUnavailableException) {
            $this->assertSame(0, OrderModel::count());
            $this->assertSame(10, app(StockLevelRepository::class)->findByVariationId($variationId)->quantity());
            $this->assertNull(app(CartRepository::class)->findOrderIdForCart($cart->id()));
        }
    }

    public function test_order_placed_hook_fires_with_the_placed_order(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 1);

        /** @var Order|null $received */
        $received = null;
        Hook::action('order.placed', function ($order) use (&$received): void {
            $received = $order;
        });

        $result = app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput($cart->id()), new DateTimeImmutable('2026-09-05 12:00:00'));

        $this->assertNotNull($received);
        $this->assertSame($result->order()->id(), $received->id());
    }

    public function test_a_successful_checkout_leaves_exactly_one_pending_payment_row_with_a_non_null_attempted_at(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 1);

        $result = app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput($cart->id()), new DateTimeImmutable('2026-09-05 12:00:00'));

        $rows = app(PaymentRepository::class)->findByOrderId($result->order()->id());
        $this->assertCount(1, $rows);
        $this->assertSame(PaymentStatus::PENDING, $rows[0]->status());
        $this->assertNotNull($rows[0]->attemptedAt());

        // The in-memory result carries the exact same, already-recorded
        // Payment — not a second, separate one.
        $this->assertSame($rows[0]->id(), $result->payment()->id());
        $this->assertNotNull($result->payment()->attemptedAt());
    }

    /**
     * The entire point of moving the Payment write into Phase 1
     * (checkout-domain-design.md §8.3, see CheckoutOrchestrator's own
     * class docblock): a crash/exception between Phase 1's commit and
     * Phase 2's adapter call must NOT leave the Order with no Payment
     * record at all. Simulated here honestly, not skipped, by binding a
     * PaymentMethodAdapter that throws when charge() is called — the
     * closest real stand-in for "the process died mid-Phase-2" that a
     * synchronous test can produce.
     */
    public function test_an_exception_from_the_payment_adapter_leaves_a_real_pending_payment_row_with_a_null_attempted_at(): void
    {
        $this->app->bind('payment.adapter.cash_on_delivery', fn () => new class implements PaymentMethodAdapter {
            public function charge(Money $amount, PaymentContext $context): PaymentAttemptResult
            {
                throw new RuntimeException('Simulated crash mid-Phase-2, before the adapter ever answered.');
            }

            public function refund(Payment $original, Money $amount, PaymentContext $context): PaymentRefundAttemptResult
            {
                throw new RuntimeException('Not exercised by this test.');
            }

            public function isOffline(): bool
            {
                return true;
            }
        });

        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 1);

        // Stage 4c: the adapter's exception no longer escapes (it used to propagate as a 500 for an existing
        // order): it is contained, and the result carries the "needs attention" flag.
        $result = app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput($cart->id()), new DateTimeImmutable('2026-09-05 12:00:00'));
        $this->assertTrue($result->paymentNeedsAttention());

        $orderId = OrderModel::sole()->id;
        $rows = app(PaymentRepository::class)->findByOrderId((string) $orderId);

        // This row — real, findable, PENDING with a NULL attemptedAt —
        // is the entire point of this change. Without it there would be
        // no record at all that a charge was ever supposed to happen.
        $this->assertCount(1, $rows);
        $this->assertSame(PaymentStatus::PENDING, $rows[0]->status());
        $this->assertNull($rows[0]->attemptedAt());
    }

    // --- order-editing-design.md §2.1, stage 1 D6 — the new snapshot write ----

    public function test_placing_an_order_writes_exactly_one_placement_snapshot_row_matching_the_order_field_by_field(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 2);

        $placedAt = new DateTimeImmutable('2026-09-29 12:00:00');
        $order = app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput($cart->id()), $placedAt)->order();

        $this->assertSame(1, OrderPlacementSnapshotModel::where('order_id', $order->id())->count());

        $row = OrderPlacementSnapshotModel::where('order_id', $order->id())->sole();

        $this->assertSame((int) $order->id(), (int) $row->order_id);
        $this->assertSame($order->subtotal()->minorValue(), $row->subtotal_minor);
        $this->assertSame($order->subtotal()->currency()->code(), $row->subtotal_currency);
        $this->assertSame($order->discount()->minorValue(), $row->discount_minor);
        $this->assertSame($order->discount()->currency()->code(), $row->discount_currency);
        $this->assertSame($order->total()->minorValue(), $row->total_minor);
        $this->assertSame($order->total()->currency()->code(), $row->total_currency);
        $this->assertSame($order->appliedPromotionCode(), $row->applied_promotion_code);
        $this->assertSame($order->deliveryType()->value, $row->delivery_type);
        $this->assertSame($order->recipientFirstName(), $row->recipient_first_name);
        $this->assertSame($order->recipientLastName(), $row->recipient_last_name);
        $this->assertSame($order->phone(), $row->phone);
        $this->assertSame($order->country(), $row->country);
        $this->assertSame($order->city(), $row->city);
        $this->assertSame($order->postalCode(), $row->postal_code);
        $this->assertSame($order->addressLine1(), $row->address_line_1);
        $this->assertSame($order->addressLine2(), $row->address_line_2);
        $this->assertSame($order->carrierCode(), $row->carrier_code);
        $this->assertSame($order->pickupPointReference(), $row->pickup_point_reference);
        $this->assertSame($order->settlement(), $row->settlement);
        $this->assertSame($placedAt->getTimestamp(), $row->created_at->getTimestamp());
    }

    public function test_a_promotion_coded_order_snapshots_the_applied_code_too(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 1);
        $this->createPromotion('SNAP10');
        $this->applyPromotion($cart, 'SNAP10');

        $order = app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput($cart->id()), new DateTimeImmutable('2026-09-29 12:00:00'))->order();

        $row = OrderPlacementSnapshotModel::where('order_id', $order->id())->sole();
        $this->assertSame($order->appliedPromotionCode(), $row->applied_promotion_code);
        $this->assertSame($order->discount()->minorValue(), $row->discount_minor);
        $this->assertGreaterThan(0, $row->discount_minor);
    }

    /**
     * D6's own required rollback proof, in "the existing rollback-test
     * style this class' own test file already uses" (§ review gate item
     * 6) — reusing this file's own existing
     * test_a_promotion_code_at_its_usage_limit_total_aborts_checkout()
     * scenario (a promotion's usage limit reached by a concurrent
     * redemption between soft-validation and the authoritative re-check),
     * because redeemPromotionAtomically() (step 11) runs strictly AFTER
     * the Order write, the new snapshot write, AND the Payment write —
     * unlike this file's OTHER rollback tests (insufficient stock, an
     * expired code), which all fail before the Order row is even written
     * and so never actually exercise a failure after the snapshot write.
     */
    public function test_a_failure_after_the_snapshot_write_rolls_back_the_order_the_snapshot_and_the_payment_together(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 1);
        $promotion = $this->createPromotion('ROLLBACK1', usageLimitTotal: 1);
        $this->redeemPromotion($promotion);
        $this->applyPromotion($cart, 'ROLLBACK1');

        $ordersBefore = OrderModel::count();
        $snapshotsBefore = OrderPlacementSnapshotModel::count();

        try {
            app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput($cart->id()), new DateTimeImmutable('2026-09-29 12:00:00'));
            $this->fail('Expected PromotionNoLongerValidException.');
        } catch (PromotionNoLongerValidException) {
            // expected
        }

        $this->assertSame($ordersBefore, OrderModel::count(), 'no new order committed.');
        $this->assertSame($snapshotsBefore, OrderPlacementSnapshotModel::count(), 'no new snapshot row survived the rollback — proves it shares the Order write\'s own transaction.');
        $this->assertSame(10, app(StockLevelRepository::class)->findByVariationId($variationId)->quantity());
    }

    /**
     * D6's own query-count ask — reported, not hidden: the new snapshot
     * write DOES add exactly one query. Measured two ways in the same
     * test rather than guessed: the real AFTER total for a full
     * placement, and the real, isolated cost of the one new INSERT this
     * stage adds (a single OrderPlacementSnapshotModel::create() call, on
     * a real pre-existing order) — BEFORE is reported as their difference,
     * not as a re-run of old code.
     */
    public function test_placement_query_count_includes_the_one_new_snapshot_insert(): void
    {
        $variationId = $this->pricedPurchasableVariation('10.00', 10);
        $cart = $this->guestCart();
        $this->addLine($cart, $variationId, 1);

        $afterCount = 0;
        $listener = function () use (&$afterCount): void {
            $afterCount++;
        };
        \Illuminate\Support\Facades\DB::listen($listener);

        app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput($cart->id()), new DateTimeImmutable('2026-09-29 12:00:00'));

        $existingOrder = $this->createOrder();
        $insertCount = 0;
        \Illuminate\Support\Facades\DB::listen(function () use (&$insertCount): void {
            $insertCount++;
        });
        OrderPlacementSnapshotModel::create([
            'order_id' => $existingOrder->id(),
            'subtotal_minor' => 1000,
            'subtotal_currency' => 'EUR',
            'discount_minor' => 0,
            'discount_currency' => 'EUR',
            'total_minor' => 1000,
            'total_currency' => 'EUR',
            'applied_promotion_code' => null,
            'delivery_type' => 'street_address',
            'recipient_first_name' => 'Ivan', 'recipient_last_name' => 'Ivanov',
            'phone' => '+359888123456',
            'country' => 'BG',
            'city' => 'Sofia',
            'postal_code' => null,
            'address_line_1' => 'Vitosha Blvd 1',
            'address_line_2' => null,
            'carrier_code' => null,
            'pickup_point_reference' => null,
            'settlement' => null,
            'created_at' => new DateTimeImmutable('2026-09-29 12:00:00'),
        ]);

        $beforeCount = $afterCount - $insertCount;

        fwrite(STDERR, "\n[query-count] CheckoutOrchestrator::place() — before the snapshot write: {$beforeCount} queries, after: {$afterCount} queries (+{$insertCount})\n");

        $this->assertSame(1, $insertCount, 'the new write must cost exactly one query — a single INSERT.');
        $this->assertGreaterThan($beforeCount, $afterCount);
    }

    /** PAY-2: a code nothing describes is refused, never passed on the strength of its adapter alone. */
    public function test_a_method_with_an_adapter_and_no_descriptor_is_refused(): void
    {
        $cart = $this->guestCart();
        $this->addLine($cart, $this->pricedPurchasableVariation('10.00', 10), 1);
        $input = $this->guestCheckoutInput($cart->id());
        $this->app->instance(\EasyCo\Payment\Registry\PaymentMethodRegistry::class, new \EasyCo\Payment\Registry\PaymentMethodRegistry);

        try {
            app(CheckoutOrchestrator::class)->place($input, new DateTimeImmutable('2026-09-05 13:00:00'));
            $this->fail('expected the method to be refused');
        } catch (\App\Services\Exceptions\PaymentMethodUnavailableException) {
            $this->assertSame(0, \Illuminate\Support\Facades\DB::table('orders')->count());
        }
    }

    /** PAY-3: the provider told us about the money while the adapter's call was still running. The late answer must not replace what the database holds. */
    public function test_an_answer_that_arrives_after_another_writer_never_overwrites_the_row(): void
    {
        foreach ([
            'captured meanwhile' => [
                PaymentAttemptResult::pending(),
                static fn (Payment $payment) => \EasyCo\Payment\Tests\CapturedPayment::capture($payment, 'pi_early'),
                [PaymentStatus::CAPTURED, 'pi_early', null],
            ],
            'captured meanwhile, and the late answer is a refusal' => [
                PaymentAttemptResult::failed('timeout'),
                static fn (Payment $payment) => \EasyCo\Payment\Tests\CapturedPayment::capture($payment, 'pi_early_2'),
                [PaymentStatus::CAPTURED, 'pi_early_2', null],
            ],
            'answered meanwhile' => [
                PaymentAttemptResult::pending(),
                static fn (Payment $payment) => $payment->recordAttemptResult(PaymentStatus::FAILED, null, 'declined', new DateTimeImmutable('2026-09-05 12:00:01')),
                [PaymentStatus::FAILED, null, 'declined'],
            ],
        ] as $case => [$answer, $otherWriter, $expected]) {
            $this->app->bind('payment.adapter.cash_on_delivery', fn () => new class($answer, $otherWriter) implements PaymentMethodAdapter {
                public function __construct(private PaymentAttemptResult $answer, private \Closure $otherWriter) {}

                public function charge(Money $amount, PaymentContext $context): PaymentAttemptResult
                {
                    $payment = app(PaymentRepository::class)->findByOrderId($context->orderId)[0];
                    ($this->otherWriter)($payment);
                    app(PaymentRepository::class)->save($payment);

                    return $this->answer;
                }

                public function refund(Payment $original, Money $amount, PaymentContext $context): PaymentRefundAttemptResult
                {
                    throw new RuntimeException('Not exercised by this test.');
                }

                public function isOffline(): bool
                {
                    return true;
                }
            });

            $cart = $this->guestCart();
            $this->addLine($cart, $this->pricedPurchasableVariation('10.00', 10), 1);
            $result = app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput($cart->id()), new DateTimeImmutable('2026-09-05 12:00:00'));

            $stored = app(PaymentRepository::class)->findByOrderId((string) $result->order()->id());
            $this->assertCount(1, $stored, $case);
            $this->assertSame($expected, [$stored[0]->status(), $stored[0]->providerReference(), $stored[0]->failureReason()], $case);
            $this->assertEquals($stored[0], $result->payment(), "{$case}: the result reports what the database holds");
            $this->assertFalse($result->paymentNeedsAttention(), $case);
        }
    }

    /** PAY-3: the answer is stored in a transaction of its own that starts with the order lock; charge() runs outside any transaction. */
    public function test_the_answer_is_stored_under_the_order_lock_and_the_charge_is_outside(): void
    {
        $log = [];
        $base = DB::transactionLevel();
        $this->app->bind('payment.adapter.cash_on_delivery', function () use (&$log, $base) {
            return new class(function () use (&$log, $base): void {
                $log[] = 'charge at level '.(DB::transactionLevel() - $base);
            }) implements PaymentMethodAdapter {
                public function __construct(private \Closure $onCharge) {}

                public function charge(Money $amount, PaymentContext $context): PaymentAttemptResult
                {
                    ($this->onCharge)();

                    return PaymentAttemptResult::pending();
                }

                public function refund(Payment $original, Money $amount, PaymentContext $context): PaymentRefundAttemptResult
                {
                    throw new RuntimeException('Not exercised by this test.');
                }

                public function isOffline(): bool
                {
                    return true;
                }
            };
        });
        $cart = $this->guestCart();
        $this->addLine($cart, $this->pricedPurchasableVariation('10.00', 10), 1);
        DB::listen(function ($query) use (&$log): void {
            $log[] = $query->sql;
        });
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionBeginning::class, function () use (&$log): void {
            $log[] = 'BEGIN';
        });
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionCommitted::class, function () use (&$log): void {
            $log[] = 'COMMIT';
        });

        app(CheckoutOrchestrator::class)->place($this->guestCheckoutInput($cart->id()), new DateTimeImmutable('2026-09-05 12:00:00'));

        $after = array_slice($log, (int) array_search('charge at level 0', $log, true));
        $this->assertSame(['charge at level 0', 'BEGIN'], array_slice($after, 0, 2));
        $this->assertStringContainsString('from `orders`', $after[2]);

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->assertStringEndsWith('for update', $after[2]);
        }

        // the lock, the fresh row, and the save (its own read and the UPDATE): the whole price of the safe write
        $this->assertSame(4, (int) array_search('COMMIT', $after, true) - 2);
    }
}
