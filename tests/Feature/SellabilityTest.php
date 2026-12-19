<?php

namespace Tests\Feature;

use App\Services\PriceSort\ProductSortPriceRefresher;
use App\Services\SellabilityMode;
use App\Services\SellabilityPolicy;
use App\Storefront\Reader\CatalogReader;
use App\Storefront\ReadModels\ListingPage;
use App\Storefront\ReadModels\ListingQuery;
use EasyCo\Catalog\Persistence\Eloquent\VariationModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Storefront\BuildsStorefrontCatalog;
use Tests\TestCase;

/**
 * VAL-4a.2: one answer to «can this variation be sold / does it count» (App\Services\SellabilityPolicy). What the cart refuses is not priced, sorted, listed as a size or matched by a
 * filter; a product with nothing to sell reads as sold out. A HIDDEN product stays sellable by a direct link.
 */
final class SellabilityTest extends TestCase
{
    use BuildsStorefrontCatalog;
    use RefreshDatabase;

    private const SIZE = 1;
    private const SMALL = 1001;
    private const MEDIUM = 1002;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.public.url' => 'https://cdn.test/storage']);
        $this->withHeader('Referer', 'http://localhost/');
        $this->seedPricing();
        $this->makeAttribute(self::SIZE, 'Size', ['S', 'M']);
        DB::table('catalog_attribute_definitions')->where('id', self::SIZE)->update(['display_type' => 'buttons']);
        Cache::flush();
    }

    /** A variable product, size S at 9.00 and size M at 12.00, both in stock; S is not purchasable. */
    private function mixed(int $id = 1): void
    {
        $this->sizes($id, 'mixed', [
            ['attrs' => [self::SIZE => 'S'], 'price' => '9.00', 'stock' => 3, 'purchasable' => false],
            ['attrs' => [self::SIZE => 'M'], 'price' => '12.00', 'stock' => 3],
        ]);
    }

    /** A variable product whose only variation is in stock and not purchasable. */
    private function nothingToSell(int $id): void
    {
        $this->sizes($id, 'nothing', [['attrs' => [self::SIZE => 'S'], 'price' => '9.00', 'stock' => 3, 'purchasable' => false]]);
    }

    /** @param list<array<string, mixed>> $variations */
    private function sizes(int $id, string $slug, array $variations, array $extra = []): void
    {
        $this->makeProduct($id, $extra + ['type' => 'variable', 'name' => $slug, 'slug' => $slug, 'variations' => $variations]);

        DB::table('catalog_product_attributes')->insert([
            'product_id' => $id, 'attribute_definition_id' => self::SIZE, 'is_variation_axis' => true, 'sort_order' => 0,
            'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00',
        ]);
    }

    private function refresh(): void
    {
        app(ProductSortPriceRefresher::class)->refresh(DB::table('catalog_products')->pluck('id')->all());
    }

    /** @param array<int, list<int>> $filters */
    private function listing(array $request = [], array $filters = []): ListingPage
    {
        $this->app->forgetScopedInstances();

        return app(CatalogReader::class)->listing(ListingQuery::fromRequestArray($request), $filters);
    }

    /** @return list<string> */
    private function slugs(ListingPage $page): array
    {
        return array_map(static fn ($card) => $card->slug, $page->items);
    }

    private function add(int|string $variationId)
    {
        return $this->postJson('/api/cart/lines', ['variation_id' => (string) $variationId, 'quantity' => 1]);
    }

    public function test_an_unpurchasable_size_gives_no_price_no_size_and_no_filter_match(): void
    {
        $this->mixed();
        $this->makeProduct(2, ['slug' => 'ten', 'price' => '10.00', 'stock' => 1]);
        $this->refresh();

        $cards = collect($this->listing()->items)->keyBy('slug');
        $this->assertSame(1200, $cards['mixed']->price->fromMinor, 'the 9.00 size is not priced');
        $this->assertSame(1200, $cards['mixed']->price->toMinor);
        $this->assertTrue($cards['mixed']->inStock);

        $this->assertSame(1200, (int) DB::table('catalog_products')->where('id', 1)->value('price_from_minor'));
        $this->assertSame(['ten', 'mixed'], $this->slugs($this->listing(['sort' => 'price_asc'])), 'sorted by 12.00, not by 9.00');

        $this->assertSame([], $this->slugs($this->listing([], [self::SIZE => [self::SMALL]])), 'no in-stock S to buy');
        $this->assertSame(['mixed'], $this->slugs($this->listing([], [self::SIZE => [self::MEDIUM]])));

        $this->app->forgetScopedInstances();
        $this->get('/storefront/card-sizes?ids=1')->assertOk()->assertExactJson(['sizes' => ['1' => [['label' => 'M', 'in_stock' => true]]]]);

        $this->app->forgetScopedInstances();
        $page = app(CatalogReader::class)->product('mixed');
        $this->assertSame(1200, $page->price->fromMinor, 'the page agrees with the card');
        $this->assertSame(1200, $page->price->toMinor);
        $this->assertSame([false, true], array_map(static fn ($v) => $v->purchasable, $page->variations), 'S stays on the page, as an option that cannot be taken');
    }

    public function test_a_product_with_nothing_to_sell_has_no_price_and_reads_as_sold_out(): void
    {
        $this->nothingToSell(1);
        $this->makeProduct(2, ['slug' => 'ten', 'price' => '10.00', 'stock' => 1]);
        $this->refresh();

        $row = DB::table('catalog_products')->where('id', 1)->first(['price_from_minor', 'is_available']);
        $this->assertNull($row->price_from_minor);
        $this->assertFalse((bool) $row->is_available);

        // the shop hides its sold-out products (the default): neither the list nor a filter has it
        $this->assertSame(['ten'], $this->slugs($this->listing()));
        $this->assertSame([], $this->slugs($this->listing([], [self::SIZE => [self::SMALL]])));

        $this->app->forgetScopedInstances();
        $page = app(CatalogReader::class)->product('nothing');
        $this->assertNull($page->price);
        $this->assertFalse($page->inStock);

        // shown with the sold-out ones: no price, sold out, and still not an in-stock S
        $this->showSoldOutProducts();
        $cards = collect($this->listing()->items)->keyBy('slug');
        $this->assertNull($cards['nothing']->price);
        $this->assertFalse($cards['nothing']->inStock);
        $this->assertSame([], $this->slugs($this->listing([], [self::SIZE => [self::SMALL]])));
        $this->assertSame(['ten', 'nothing'], $this->slugs($this->listing(['sort' => 'price_asc'])), 'no price sorts last');
    }

    public function test_switching_the_flag_off_in_the_model_refreshes_the_stored_price(): void
    {
        $this->sizes(1, 'mixed', [
            ['attrs' => [self::SIZE => 'S'], 'price' => '9.00', 'stock' => 3],
            ['attrs' => [self::SIZE => 'M'], 'price' => '12.00', 'stock' => 3],
        ]);
        $this->refresh();
        $this->assertSame(900, (int) DB::table('catalog_products')->where('id', 1)->value('price_from_minor'));

        $variation = VariationModel::query()->findOrFail(101);
        $variation->is_purchasable = false;
        $variation->save();

        $this->assertSame(1200, (int) DB::table('catalog_products')->where('id', 1)->value('price_from_minor'));
    }

    public function test_an_invisible_variation_is_refused_by_the_cart_like_an_unknown_one(): void
    {
        $this->sizes(1, 'mixed', [
            ['attrs' => [self::SIZE => 'S'], 'price' => '9.00', 'stock' => 3, 'visible' => false],
            ['attrs' => [self::SIZE => 'M'], 'price' => '12.00', 'stock' => 3],
        ]);

        $unknown = $this->add(999999)->assertStatus(422);
        $invisible = $this->add(101)->assertStatus(422);

        $this->assertSame($unknown->json(), $invisible->json());
        $this->assertStringNotContainsString('101', (string) $invisible->getContent());
        $this->assertNull($this->getJson('/api/cart')->json('cart_id'));

        // the admin order editor keeps its own rule: is_visible is not asked
        $policy = app(SellabilityPolicy::class);
        $this->assertTrue($policy->allows(101, SellabilityMode::ADMIN));
        $this->assertFalse($policy->allows(101, SellabilityMode::CART));
    }

    public function test_a_variation_made_invisible_after_it_was_added_is_no_longer_counted(): void
    {
        $this->mixed();
        $this->add(102)->assertStatus(201);

        DB::table('catalog_variations')->where('id', 102)->update(['is_visible' => false]);
        $this->app->forgetScopedInstances();

        $cart = $this->getJson('/api/cart')->assertOk();
        $this->assertFalse($cart->json('lines.0.price_available'));
        $this->assertSame(0, $cart->json('subtotal.minor'));
        $this->patchJson('/api/cart/lines/102', ['quantity' => 2])->assertStatus(422);
    }

    public function test_a_hidden_product_and_a_simple_product_can_still_be_added(): void
    {
        // a simple product's universal variation is never «visible»: that flag is not asked of it
        $this->makeProduct(1, ['slug' => 'simple', 'price' => '5.00', 'stock' => 1]);
        $this->makeProduct(2, ['slug' => 'hidden', 'price' => '5.00', 'stock' => 1, 'visibility' => 'hidden']);
        $this->sizes(3, 'hidden-sizes', [['attrs' => [self::SIZE => 'M'], 'price' => '5.00', 'stock' => 1]], ['visibility' => 'hidden']);

        $this->assertFalse((bool) DB::table('catalog_variations')->where('id', 101)->value('is_visible'));

        foreach ([101, 201, 301] as $variationId) {
            $this->add($variationId)->assertStatus(201);
        }

        $this->assertSame([], $this->slugs($this->listing([], [self::SIZE => [self::MEDIUM]])), 'hidden stays out of the lists');
    }
}
