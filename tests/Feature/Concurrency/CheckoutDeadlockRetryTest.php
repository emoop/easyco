<?php

namespace Tests\Feature\Concurrency;

use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Product;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\StockLevel;
use EasyCo\Pricing\Contracts\PriceListItemRepository;
use EasyCo\Pricing\Contracts\PriceListRepository;
use EasyCo\Pricing\Enums\PriceListItemTargetType;
use EasyCo\Pricing\Enums\PriceListMode;
use EasyCo\Pricing\Money;
use EasyCo\Pricing\Price;
use EasyCo\Pricing\PriceList;
use EasyCo\Pricing\PriceListItem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PDOException;
use Tests\Concerns\ProvidesCheckoutShipping;
use Tests\Concerns\RacesTwoSessions;
use Tests\TestCase;

/**
 * SEC-5b.1: a deadlock inside the checkout's placement transaction is retried ONCE, the whole transaction (CheckoutOrchestrator::
 * retryingOneDeadlock). The deadlock is raised for real-shaped — a QueryException with SQLSTATE 40001 / 1213, as MySQL reports it —
 * right after the cart claim, i.e. after the stock, the order, its payment and the redemption were written: the retry must find all
 * of that rolled back and write it exactly once. No RefreshDatabase: the retry is only for a transaction the checkout opened itself.
 */
class CheckoutDeadlockRetryTest extends TestCase
{
    use ProvidesCheckoutShipping;
    use RacesTwoSessions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRace();
        Queue::fake();
        $this->withHeader('Referer', 'http://localhost/');
    }

    protected function tearDown(): void
    {
        $this->tearDownRace();
        parent::tearDown();
        $this->assertRaceLeftDatabaseClean();
    }

    private function variation(int $stock): string
    {
        $product = Product::createSimple('Deadlock Product', 'DL-1', 'deadlock-product', createdAt: now()->toDateTimeImmutable());
        $product->publish();
        app(ProductRepository::class)->save($product);
        $variationId = (string) $product->variations()[0]->id();

        $list = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
        app(PriceListRepository::class)->save($list);
        app(PriceListItemRepository::class)->save(new PriceListItem(null, $list->id(), PriceListItemTargetType::VARIATION, $variationId, Price::exclusiveOfTax(Money::fromDecimal('50.00', 'EUR'), 0)));
        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, $stock));

        return $variationId;
    }

    /** @return array{0: string, 1: string} the cart id and the variation */
    private function cartWithOneUnit(): array
    {
        $variationId = $this->variation(5);
        $cartId = (string) $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => 1])->assertStatus(201)->json('cart_id');

        return [$cartId, $variationId];
    }

    private function checkout(string $cartId): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/checkout', [
            'cart_id' => $cartId,
            'email' => 'deadlock@example.com',
            'recipient_first_name' => 'Dina', 'recipient_last_name' => 'Lock',
            'phone' => '+359888222333',
            'payment_method' => 'cash_on_delivery',
            'delivery_type' => 'street_address',
            'country' => 'BG', 'city' => 'Sofia', 'postal_code' => '1000', 'address_line_1' => 'Vitosha Blvd 1',
            ...$this->shippingPayload(),
        ]);
    }

    /** Raises $times errors shaped like MySQL's [$sqlState, $code] right after the cart claim UPDATE; returns the counter of raised ones. */
    private function failTheClaim(int $times, string $sqlState = '40001', int $code = 1213): \ArrayObject
    {
        $raised = new \ArrayObject(['n' => 0]);

        DB::listen(function (QueryExecuted $query) use ($raised, $times, $sqlState, $code): void {
            if ($raised['n'] >= $times || ! str_starts_with(strtolower($query->sql), 'update `carts` set `order_id`')) {
                return;
            }

            $raised['n']++;
            $pdo = new PDOException('SQLSTATE['.$sqlState.']: simulated', 0);
            $pdo->errorInfo = [$sqlState, $code, 'simulated by the test'];

            throw new QueryException($query->connectionName, $query->sql, $query->bindings, $pdo);
        });

        return $raised;
    }

    private function stockOf(string $variationId): int
    {
        return (int) DB::table('stock_levels')->where('variation_id', $variationId)->value('quantity');
    }

    public function test_one_deadlock_is_retried_and_the_order_is_placed_exactly_once(): void
    {
        [$cartId, $variationId] = $this->cartWithOneUnit();
        Log::spy();
        $raised = $this->failTheClaim(1);

        $this->checkout($cartId)->assertStatus(201);

        $this->assertSame(1, $raised['n'], 'the first attempt deadlocked after writing the order, the stock and the payment');
        $this->assertSame(1, DB::table('orders')->count(), 'the retry wrote the order once: the first attempt was rolled back completely');
        $this->assertSame(1, DB::table('payments')->count());
        $this->assertSame(1, DB::table('order_placement_snapshots')->count());
        $this->assertSame(4, $this->stockOf($variationId), 'one unit taken, not two');
        $this->assertSame((string) DB::table('orders')->value('id'), (string) DB::table('carts')->where('id', $cartId)->value('order_id'));
        Log::shouldHaveReceived('warning')->with('checkout.deadlock_retried', \Mockery::any())->once();
    }

    public function test_a_second_deadlock_is_answered_as_before_and_nothing_is_written(): void
    {
        [$cartId, $variationId] = $this->cartWithOneUnit();
        $raised = $this->failTheClaim(2);

        $this->checkout($cartId)->assertStatus(500)->assertJsonPath('reason', 'checkout_failed');

        $this->assertSame(2, $raised['n'], 'retried once, not more');
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame(5, $this->stockOf($variationId));
        $this->assertNull(DB::table('carts')->where('id', $cartId)->value('order_id'), 'the cart is kept for the buyer\'s retry');
    }

    public function test_a_lock_wait_timeout_is_not_retried(): void
    {
        [$cartId, $variationId] = $this->cartWithOneUnit();
        $raised = $this->failTheClaim(1, 'HY000', 1205);

        $this->checkout($cartId)->assertStatus(500)->assertJsonPath('reason', 'checkout_failed');

        $this->assertSame(1, $raised['n'], 'it already waited innodb_lock_wait_timeout once; no second wait');
        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(5, $this->stockOf($variationId));
    }
}
