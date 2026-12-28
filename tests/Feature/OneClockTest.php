<?php

namespace Tests\Feature;

use App\Filament\Resources\PriceListResource;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\ActivityLogModel;
use App\Services\ActivityLogger;
use App\Services\PromotionUsageContext;
use App\Services\PromotionValidator;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Settings\StoreTimezone;
use App\Storefront\Appearance\StorefrontAppearance;
use App\Support\StoreDateTime;
use DateTimeImmutable;
use EasyCo\Account\Account;
use EasyCo\Account\Contracts\AccountRepository;
use EasyCo\Account\Contracts\PasswordHasher;
use EasyCo\Cart\Cart;
use EasyCo\Cart\Contracts\CartRepository;
use EasyCo\Cart\Persistence\Eloquent\CartModel;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Persistence\Eloquent\ProductModel;
use EasyCo\Catalog\Product;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\StockLevel;
use EasyCo\Pricing\Contracts\PriceContext;
use EasyCo\Pricing\Contracts\PriceListItemRepository;
use EasyCo\Pricing\Contracts\PriceListRepository;
use EasyCo\Pricing\Contracts\PriceRangeResolver;
use EasyCo\Pricing\Contracts\PriceResolver;
use EasyCo\Pricing\Enums\PriceListItemTargetType;
use EasyCo\Pricing\Enums\PriceListMode;
use EasyCo\Pricing\Money;
use EasyCo\Pricing\Price;
use EasyCo\Pricing\PriceList;
use EasyCo\Pricing\PriceListItem;
use EasyCo\Pricing\Persistence\Eloquent\PriceListModel;
use EasyCo\Promotions\Enums\PromotionDiscountType;
use EasyCo\Promotions\Promotion;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\Feature\Mail\PlacesOrdersForMail;
use Tests\TestCase;

/**
 * VAL-4f: ONE source of «now» (`now()` in app/, a parameter in a package). Each business decision that used to read the system clock by itself follows the FROZEN clock now (`Carbon::setTestNow()`): the promotion's
 * validity, the price list's window (the price and the status), the store's day and the nightly refresh hour, the top banner's window, the cart's expiry and its pruning, the payment attempt and the other writes below. The dialogs'
 * own times are tested in `PaymentReceiptDialogTest` and `OrderRefundDialogTest`; the settlement lines' time in the OperationalSales package test.
 */
class OneClockTest extends TestCase
{
    use ActsAsMailStaff;
    use PlacesOrdersForMail;
    use RefreshDatabase;

    private static int $counter = 0;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function inSofia(): void
    {
        app(SiteSettingsRepository::class)->set('site.timezone', 'Europe/Sofia');
    }

    // ---- the store's day and the nightly hour ----

    public function test_the_stores_today_changes_at_the_stores_midnight(): void
    {
        $this->inSofia();

        Carbon::setTestNow('2031-06-30 20:59:59'); // 23:59:59 in Sofia (UTC+3)
        $this->assertSame('2031-06-30', app(StoreTimezone::class)->today());

        Carbon::setTestNow('2031-06-30 21:00:00'); // 00:00:00
        $this->assertSame('2031-07-01', app(StoreTimezone::class)->today());
    }

    public function test_the_nightly_price_refresh_runs_at_0330_shop_time_by_the_frozen_clock(): void
    {
        $this->inSofia();
        $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'prices:refresh-from'));
        $this->assertNotNull($event, 'the nightly refresh is scheduled');

        Carbon::setTestNow('2031-06-30 00:29:00'); // 03:29 in Sofia
        $this->assertFalse($event->filtersPass($this->app));

        Carbon::setTestNow('2031-06-30 00:30:00'); // 03:30
        $this->assertTrue($event->filtersPass($this->app));

        Carbon::setTestNow('2031-06-30 00:31:00'); // 03:31
        $this->assertFalse($event->filtersPass($this->app));
    }

    // ---- promotion validity ----

    public function test_a_promotion_that_ends_at_2359_store_time_is_valid_at_2358_and_not_at_midnight(): void
    {
        $this->inSofia();
        $promotion = Promotion::create(
            code: 'clock-'.(++self::$counter),
            discountType: PromotionDiscountType::PERCENTAGE,
            percentageBasisPoints: 1000,
            validUntil: StoreDateTime::parse('2031-06-30 23:59:00'),
        );
        $line = ['variationId' => 'v1', 'lineTotal' => Money::fromDecimal('10.00', 'EUR'), 'productId' => null, 'matchingScopeReferenceIds' => [], 'isDiscounted' => false];
        $validate = fn () => (new PromotionValidator)->validate($promotion, [], Money::fromDecimal('10.00', 'EUR'), null, [$line], new PromotionUsageContext(false, 0, 0));

        Carbon::setTestNow('2031-06-30 20:58:00'); // 23:58 in Sofia
        $this->assertTrue($validate()->isValid());

        Carbon::setTestNow('2031-06-30 21:00:00'); // 00:00 the next day
        $result = $validate();
        $this->assertFalse($result->isValid());
        $this->assertSame('expired', $result->reason());
    }

    // ---- prices ----

    private function regularPrice(string $variationId, string $price): void
    {
        $regular = PriceList::createSystemList('Regular Prices', PriceListMode::FIXED_ITEMS, priority: 0);
        app(PriceListRepository::class)->save($regular);
        app(PriceListItemRepository::class)->save(new PriceListItem(null, $regular->id(), PriceListItemTargetType::VARIATION, $variationId, Price::exclusiveOfTax(Money::fromDecimal($price, 'EUR'), 0)));
    }

    public function test_a_price_list_window_decides_the_price_by_the_frozen_clock_in_both_resolvers(): void
    {
        $this->regularPrice('variation-1', '10.00');
        $campaign = PriceList::create('Ends 2031-06-30 12:00 UTC', PriceListMode::PERCENTAGE_OFF_REGULAR, priority: 10, validUntil: new DateTimeImmutable('2031-06-30 12:00:00'), percentageBasisPoints: 2000);
        app(PriceListRepository::class)->save($campaign);
        $context = new PriceContext(priceableId: 'variation-1', quantity: 1, currency: 'EUR');

        Carbon::setTestNow('2031-06-30 11:59:00');
        $this->assertSame(800, app(PriceResolver::class)->resolve($context)->final->gross()->minorValue(), 'resolve(): inside the window');
        $this->assertSame(800, app(PriceRangeResolver::class)->resolveQuotes([$context])['variation-1']->final->gross()->minorValue(), 'resolveQuotes(): inside the window');

        Carbon::setTestNow('2031-06-30 12:01:00');
        $this->assertSame(1000, app(PriceResolver::class)->resolve($context)->final->gross()->minorValue(), 'resolve(): after the window');
        $this->assertSame(1000, app(PriceRangeResolver::class)->resolveQuotes([$context])['variation-1']->final->gross()->minorValue(), 'resolveQuotes(): after the window');
    }

    public function test_the_price_list_status_follows_the_frozen_clock(): void
    {
        $campaign = PriceList::create('Window', PriceListMode::PERCENTAGE_OFF_REGULAR, priority: 10, validFrom: new DateTimeImmutable('2031-06-30 10:00:00'), validUntil: new DateTimeImmutable('2031-06-30 12:00:00'), percentageBasisPoints: 1000);
        app(PriceListRepository::class)->save($campaign);
        $model = PriceListModel::find($campaign->id());

        foreach (['2031-06-30 09:59:00' => 'planned', '2031-06-30 11:00:00' => 'active', '2031-06-30 12:01:00' => 'expired'] as $at => $status) {
            Carbon::setTestNow($at);
            $this->assertSame($status, PriceListResource::statusOf($model), $at);
        }
    }

    // ---- the top banner ----

    public function test_the_banner_window_follows_the_frozen_clock(): void
    {
        $this->inSofia();
        $appearance = app(StorefrontAppearance::class);
        $appearance->previewBanner(['enabled' => true, 'text' => 'Sale', 'url' => null, 'label' => null, 'starts_at' => '2031-07-01 10:00', 'ends_at' => '2031-07-01 12:00'], null);

        Carbon::setTestNow('2031-07-01 06:59:00'); // 09:59 in Sofia
        $this->assertNull($appearance->banner());

        Carbon::setTestNow('2031-07-01 07:00:00'); // 10:00
        $this->assertSame('Sale', $appearance->banner()['text']);

        Carbon::setTestNow('2031-07-01 09:00:00'); // 12:00: the end is exclusive
        $this->assertNull($appearance->banner());
    }

    // ---- carts ----

    public function test_pruning_carts_follows_the_frozen_clock(): void
    {
        app(CartRepository::class)->save(Cart::forGuest('token-clock', new DateTimeImmutable('2031-03-04 12:00:00')));

        Carbon::setTestNow('2031-03-04 11:59:00');
        $this->artisan('cart:prune')->expectsOutputToContain('Pruned 0 expired cart(s).')->assertExitCode(0);
        $this->assertSame(1, CartModel::count());

        Carbon::setTestNow('2031-03-04 12:01:00');
        $this->artisan('cart:prune')->expectsOutputToContain('Pruned 1 expired cart(s).')->assertExitCode(0);
        $this->assertSame(0, CartModel::count());
    }

    private function purchasableVariation(): string
    {
        $n = ++self::$counter;
        $product = Product::createSimple("Clock {$n}", "CLOCK-{$n}", "clock-{$n}", createdAt: now()->toDateTimeImmutable());
        $product->publish();
        app(ProductRepository::class)->save($product);
        $variationId = $product->variations()[0]->id();
        app(StockLevelRepository::class)->save(StockLevel::forVariation($variationId, 5));

        return $variationId;
    }

    public function test_a_new_guest_cart_expires_ten_days_after_the_frozen_now_and_a_merged_account_cart_thirty(): void
    {
        $this->withHeader('Referer', 'http://localhost/');
        $variationId = $this->purchasableVariation();
        $this->regularPrice($variationId, '10.00');

        $account = Account::register(\EasyCo\Values\EmailAddress::from('clock@example.com'), app(PasswordHasher::class)->hash('password123'));
        app(AccountRepository::class)->save($account);
        \EasyCo\Account\Persistence\Eloquent\AccountModel::whereKey($account->id())->update(['email_verified_at' => now()]);

        Carbon::setTestNow('2031-03-04 10:00:00');
        $this->postJson('/api/cart/lines', ['variation_id' => $variationId, 'quantity' => 1])->assertStatus(201);
        $this->assertSame('2031-03-14 10:00:00', CartModel::first()->expires_at->format('Y-m-d H:i:s'), 'a guest cart: 10 days');

        Carbon::setTestNow('2031-03-05 08:00:00');
        $this->postJson('/api/account/login', ['email' => 'clock@example.com', 'password' => 'password123'])->assertStatus(200);
        $this->assertSame('2031-04-04 08:00:00', CartModel::where('account_id', $account->id())->first()->expires_at->format('Y-m-d H:i:s'), 'the account cart it was merged into: 30 days');
    }

    // ---- writes with a time ----

    public function test_the_payment_attempt_of_a_placed_order_is_stamped_with_the_frozen_now(): void
    {
        $this->setUpPlacesOrders();
        $this->inSofia();
        Carbon::setTestNow('2031-03-04 10:00:00');

        $placed = $this->placeMailOrder();

        $this->assertSame('2031-03-04 10:00:00', (string) DB::table('payments')->where('order_id', $placed['order_id'])->value('attempted_at'));
    }

    public function test_the_activity_log_stamps_an_entry_with_the_frozen_now(): void
    {
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');
        Carbon::setTestNow('2031-03-04 10:00:00');

        app(ActivityLogger::class)->logCreated('brand', 'brand-clock');

        $this->assertSame('2031-03-04 10:00:00', (string) ActivityLogModel::query()->where('entity_id', 'brand-clock')->value('occurred_at'));
    }

    public function test_promoting_a_product_stamps_its_timeline_with_the_frozen_now(): void
    {
        $this->actAsPanelAdministrator();
        $product = Product::createSimple('Old one', 'SKU-OLD-CLOCK', 'old-one-clock', createdAt: now()->toDateTimeImmutable());
        app(ProductRepository::class)->save($product);
        Carbon::setTestNow('2031-03-04 10:00:00');

        Livewire::test(ListProducts::class)->set('statusView', 'all')->callTableAction('promote', ProductModel::find($product->id()));

        $this->assertSame('2031-03-04 10:00:00', ProductModel::find($product->id())->timeline_at->format('Y-m-d H:i:s'));
    }
}
