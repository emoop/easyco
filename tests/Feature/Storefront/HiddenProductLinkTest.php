<?php

namespace Tests\Feature\Storefront;

use App\Storefront\Cache\CachePurgeCollector;
use App\Storefront\Cache\CachePurger;
use App\Storefront\Cache\RecordingPurger;
use App\Storefront\Reader\CatalogReader;
use App\Storefront\Reader\ImageSetBuilder;
use App\Storefront\ReadModels\ListingPage;
use App\Storefront\ReadModels\ListingQuery;
use App\Storefront\ReadModels\ListingScope;
use App\Storefront\Search\ProductSearch;
use App\Storefront\Search\SearchQuery;
use App\Storefront\Search\SearchSort;
use EasyCo\Catalog\Persistence\Eloquent\ProductModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Storefront\Cache\BuildsCacheShop;
use Tests\TestCase;

/**
 * VAL-4a.3 (owner decision B-2): a HIDDEN active product opens by its direct link, `noindex, nofollow`, and can be bought; it is found NO other way. One assertion per place
 * that lists products. The shop is BuildsCacheShop's; product 9 «Secret Coat» is hidden and is the ONLY product of brand «Ghost», tag «Phantom», season «Never», collection
 * «Vault» and category «Cellar», and the only one with size XL.
 */
final class HiddenProductLinkTest extends TestCase
{
    use BuildsCacheShop;
    use BuildsMenus;
    use RefreshDatabase;

    private const HIDDEN = 9;
    private const SIZE = 1;
    private const XL = 1002;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop();
        $this->withHeader('Referer', 'http://localhost/');

        $this->makeBrand(2, 'Ghost', 'ghost');
        $this->makeTag(2, 'Phantom', 'phantom');
        $this->makeCategory(3, 'Cellar', 'cellar');
        DB::table('catalog_seasons')->insert(['id' => 2, 'name' => 'Never', 'slug' => 'never', 'created_at' => self::STAMP, 'updated_at' => self::STAMP]);
        DB::table('catalog_collections')->insert(['id' => 2, 'name' => 'Vault', 'slug' => 'vault', 'created_at' => self::STAMP, 'updated_at' => self::STAMP]);
        $this->makeAttribute(self::SIZE, 'Size', ['M', 'XL']);

        $this->makeProduct(self::HIDDEN, [
            'name' => 'Secret Coat', 'slug' => 'secret-coat', 'visibility' => 'hidden', 'type' => 'variable', 'featured' => true,
            'categories' => [1, 3], 'brand' => 2, 'tags' => [2], 'timeline' => '2026-06-01 10:00:00',
            'variations' => [
                ['attrs' => [self::SIZE => 'XL'], 'price' => '40.00', 'stock' => 2, 'sku' => 'COAT-XL'],
                ['attrs' => [self::SIZE => 'M'], 'price' => '40.00', 'stock' => 2, 'sku' => 'COAT-OFF', 'visible' => false],
            ],
        ]);
        DB::table('catalog_products')->where('id', self::HIDDEN)->update(['season_id' => 2]);
        DB::table('catalog_product_collections')->insert(['product_id' => self::HIDDEN, 'collection_id' => 2]);
        DB::table('catalog_attribute_definitions')->where('id', self::SIZE)->update(['display_type' => 'buttons']);
        DB::table('catalog_product_attributes')->insert(['product_id' => self::HIDDEN, 'attribute_definition_id' => self::SIZE, 'is_variation_axis' => true, 'sort_order' => 0, 'created_at' => self::STAMP, 'updated_at' => self::STAMP]);
        $this->fresh();
    }

    private function reader(): CatalogReader
    {
        $this->fresh();

        return app(CatalogReader::class);
    }

    private function html(string $url): string
    {
        $this->fresh();

        return (string) $this->get($url)->getContent();
    }

    /** @return list<string> */
    private function slugs(ListingPage $page): array
    {
        return array_map(static fn ($card) => $card->slug, $page->items);
    }

    // ------------------------------------------------------------------ the page

    public function test_a_hidden_active_product_opens_by_its_link_and_says_not_to_index_it(): void
    {
        $this->makeImage(1, self::HIDDEN);
        $this->fresh();

        $response = $this->get('/product/secret-coat')->assertOk();
        $html = (string) $response->getContent();

        $response->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
        $this->assertStringContainsString('Secret Coat', $html);
        $this->assertSame(['901'], array_map(static fn ($variation) => $variation->id, $this->reader()->product('secret-coat')->variations), 'a variation that is not visible stays off the page');
        $this->assertStringNotContainsString('rel="canonical"', $html);
        $this->assertStringNotContainsString('application/ld+json', $html);
        // the share tags stay, so a link sent in a chat previews with the name, the picture and the price
        $this->assertStringContainsString('<meta property="og:title" content="Secret Coat">', $html);
        $this->assertMatchesRegularExpression('#<meta property="og:image" content="[^"]+p/1-medium\.webp">#', $html);
        $this->assertStringContainsString('<meta property="product:price:amount" content="40.00">', $html);
        $this->assertStringContainsString('<meta name="twitter:title" content="Secret Coat">', $html);
        $this->assertStringContainsString('href="/product-category/clothing"', $html, 'the breadcrumb keeps the category path');
        $this->assertStringContainsString('s-maxage', (string) $response->headers->get('Cache-Control'), 'cacheable like any product page');
        $this->assertContains('p9', explode(' ', (string) $response->headers->get('xkey')));
    }

    public function test_a_visible_product_page_is_not_marked(): void
    {
        $response = $this->get('/product/alpha')->assertOk();
        $html = (string) $response->getContent();

        $this->assertFalse($response->headers->has('X-Robots-Tag'));
        $this->assertStringNotContainsString('noindex', $html);
        $this->assertStringContainsString('rel="canonical"', $html);
        $this->assertStringContainsString('"@type":"Product"', $html);
    }

    public function test_a_draft_archived_or_deleted_product_is_not_found_hidden_or_not(): void
    {
        foreach ([['status' => 'draft'], ['status' => 'archived'], ['deleted_at' => self::STAMP]] as $change) {
            foreach (['hidden', 'visible'] as $visibility) {
                DB::table('catalog_products')->where('id', self::HIDDEN)->update($change + ['catalog_visibility' => $visibility]);
                $this->fresh();

                $this->get('/product/secret-coat')->assertNotFound();

                DB::table('catalog_products')->where('id', self::HIDDEN)->update(['status' => 'active', 'deleted_at' => null]);
            }
        }
    }

    // ------------------------------------------------------------------ found no other way

    public function test_the_listings_and_category_pages_do_not_hold_it(): void
    {
        foreach ([[ListingScope::ALL, null], [ListingScope::CATEGORY, 1], [ListingScope::BRAND, 2], [ListingScope::TAG, 2], [ListingScope::COLLECTION, 2]] as [$scope, $id]) {
            $this->assertNotContains('secret-coat', $this->slugs($this->reader()->listing(ListingQuery::create($scope, $id))), $scope->value);
        }

        $this->assertNotContains('secret-coat', $this->slugs($this->reader()->listing(ListingQuery::create(), ['season' => [2]])), 'season');

        foreach (['/', '/product-category/clothing', '/brand/ghost', '/product-tag/phantom', '/season/never', '/collection/vault'] as $url) {
            $this->assertStringNotContainsString('secret-coat', $this->html($url), $url);
        }

        $this->assertNull($this->reader()->category('cellar'), 'a category with only a hidden product is not shown');
        $this->assertSame([], $this->reader()->cloud(ListingScope::BRAND, 2), 'the category cloud of its brand');
    }

    public function test_search_and_its_cards_do_not_find_it(): void
    {
        foreach (['Secret', 'COAT-XL', 'Ghost'] as $words) {
            $this->assertSame([], app(ProductSearch::class)->search(SearchQuery::fromInput($words), SearchSort::NEWEST, 1, 12)->ids, $words);
        }

        $this->assertSame([], $this->reader()->cardsForIds([self::HIDDEN]), 'a stale id from a search index is dropped');
        $this->assertStringNotContainsString('secret-coat', $this->html('/search?q=Secret'));
    }

    public function test_the_product_grids_and_the_similar_products_block_do_not_hold_it(): void
    {
        foreach ([['newest', null], ['featured', null], ['category', 1], ['brand', 2], ['tag', 2], ['season', 2], ['collection', 2]] as [$kind, $entity]) {
            $slugs = array_map(static fn ($card) => $card->slug, $this->reader()->homeProducts($kind, $entity, 'newest', 24, ImageSetBuilder::SIZES_CARD));
            $this->assertNotContains('secret-coat', $slugs, $kind);
        }

        $similar = array_map(static fn ($card) => $card->slug, $this->reader()->homeProducts('similar', null, 'newest', 24, ImageSetBuilder::SIZES_CARD, null, 3));
        $this->assertNotContains('secret-coat', $similar);

        $this->get('/storefront/card-sizes?ids='.self::HIDDEN)->assertOk()->assertExactJson(['sizes' => []]);
    }

    public function test_the_sitemap_and_the_index_pages_do_not_name_it_or_what_only_it_has(): void
    {
        $products = $this->html('/sitemap/products-1.xml');
        $this->assertStringContainsString('/product/alpha', $products);
        $this->assertStringNotContainsString('secret-coat', $products);
        $this->assertSame(3, $this->reader()->sitemapProductCount());

        foreach (['/sitemap/categories.xml' => 'cellar', '/sitemap/brands.xml' => 'ghost', '/sitemap/tags.xml' => 'phantom', '/sitemap/seasons.xml' => 'never', '/sitemap/collections.xml' => 'vault', '/brand' => '/brand/ghost', '/collection' => '/collection/vault'] as $url => $name) {
            $this->assertStringNotContainsString($name, $this->html($url), $url);
        }
    }

    public function test_a_menu_item_that_names_it_is_left_out(): void
    {
        $this->saveMenu('main', [$this->menuItem('product', ['target_id' => 1, 'label' => 'The first one']), $this->menuItem('product', ['target_id' => self::HIDDEN, 'label' => 'The coat link'])]);

        $html = $this->html('/');

        $this->assertStringContainsString('The first one', $html);
        $this->assertStringNotContainsString('The coat link', $html);
    }

    public function test_the_filters_do_not_count_it(): void
    {
        $category = ListingQuery::create(ListingScope::CATEGORY, 1);

        $this->assertNotContains(self::XL, $this->reader()->filterValueIds($category, [], self::SIZE), 'no size from it');
        $this->assertNotContains(2, $this->reader()->filterValueIds($category, [], 'brand'), 'no brand from it');
        $this->assertNotContains(2, $this->reader()->filterValueIds($category, [], 'tag'), 'no tag from it');
        $this->assertSame([], $this->slugs($this->reader()->listing($category, [self::SIZE => [self::XL]])));
    }

    /** The control of the tests above: the same places DO hold it once it is visible, so their silence means something. */
    public function test_the_same_places_hold_it_once_it_is_visible(): void
    {
        DB::table('catalog_products')->where('id', self::HIDDEN)->update(['catalog_visibility' => 'visible']);
        $category = ListingQuery::create(ListingScope::CATEGORY, 1);

        foreach ([[ListingScope::ALL, null], [ListingScope::CATEGORY, 1], [ListingScope::BRAND, 2], [ListingScope::TAG, 2], [ListingScope::COLLECTION, 2]] as [$scope, $id]) {
            $this->assertContains('secret-coat', $this->slugs($this->reader()->listing(ListingQuery::create($scope, $id))), $scope->value);
        }

        foreach (['/', '/product-category/clothing', '/brand/ghost', '/product-tag/phantom', '/season/never', '/collection/vault', '/search?q=Secret', '/sitemap/products-1.xml'] as $url) {
            $this->assertStringContainsString('secret-coat', $this->html($url), $url);
        }

        foreach (['/sitemap/categories.xml' => 'cellar', '/sitemap/brands.xml' => 'ghost', '/sitemap/tags.xml' => 'phantom', '/sitemap/seasons.xml' => 'never', '/sitemap/collections.xml' => 'vault', '/brand' => '/brand/ghost', '/collection' => '/collection/vault'] as $url => $name) {
            $this->assertStringContainsString($name, $this->html($url), $url);
        }

        foreach ([['newest', null], ['featured', null], ['category', 1], ['brand', 2], ['tag', 2], ['season', 2], ['collection', 2]] as [$kind, $entity]) {
            $slugs = array_map(static fn ($card) => $card->slug, $this->reader()->homeProducts($kind, $entity, 'newest', 24, ImageSetBuilder::SIZES_CARD));
            $this->assertContains('secret-coat', $slugs, $kind);
        }

        $this->assertContains(self::XL, $this->reader()->filterValueIds($category, [], self::SIZE));
        $this->assertContains(2, $this->reader()->filterValueIds($category, [], 'brand'));
        $this->assertContains(2, $this->reader()->filterValueIds($category, [], 'tag'));
        $this->assertNotSame([], $this->reader()->cloud(ListingScope::BRAND, 2));
        $this->assertSame([self::HIDDEN], app(ProductSearch::class)->search(SearchQuery::fromInput('Secret'), SearchSort::NEWEST, 1, 12)->ids);

        $this->saveMenu('main', [$this->menuItem('product', ['target_id' => self::HIDDEN, 'label' => 'The coat link'])]);
        $this->assertStringContainsString('The coat link', $this->html('/'));

        $this->fresh();
        $this->assertNotSame(['sizes' => []], $this->get('/storefront/card-sizes?ids='.self::HIDDEN)->assertOk()->json());
    }

    // ------------------------------------------------------------------ the cart

    public function test_it_can_be_bought_and_the_cart_line_links_to_it(): void
    {
        $this->postJson('/api/cart/lines', ['variation_id' => '901', 'quantity' => 1])->assertStatus(201);
        $this->fresh();

        $this->assertSame('/product/secret-coat', $this->getJson('/api/cart')->assertOk()->json('lines.0.product_url'));

        DB::table('catalog_products')->where('id', self::HIDDEN)->update(['status' => 'archived']);
        $this->fresh();

        $this->assertNull($this->getJson('/api/cart')->assertOk()->json('lines.0.product_url'), 'no link to a page that does not open');
    }

    // ------------------------------------------------------------------ the page cache

    public function test_each_change_of_visibility_purges_its_page_and_the_lists(): void
    {
        $purger = new RecordingPurger;
        $this->app->instance(CachePurger::class, $purger);

        foreach ([['catalog_visibility' => 'visible'], ['catalog_visibility' => 'hidden'], ['status' => 'draft'], ['status' => 'active'], ['status' => 'archived']] as $change) {
            app(CachePurgeCollector::class)->reset();
            $purger->batches = [];

            ProductModel::query()->findOrFail(self::HIDDEN)->update($change);
            app(CachePurgeCollector::class)->flush();

            foreach (['p9', 'home', 'sitemap', 'c1', 'c3', 'b2', 's2', 't2', 'col2', 'idx-brand', 'idx-collection'] as $key) {
                $this->assertContains($key, $purger->keys(), json_encode($change).': '.$key);
            }
        }
    }
}
