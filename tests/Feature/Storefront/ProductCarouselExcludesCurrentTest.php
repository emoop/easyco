<?php

namespace Tests\Feature\Storefront;

use App\Storefront\Below\BelowSlots;
use App\Storefront\Below\BelowStore;
use App\Storefront\Home\HomeDrafts;
use App\Storefront\Home\HomeValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Tests\Concerns\BuildsShippingZones;
use Tests\TestCase;

/**
 * A «Карусел с продукти» below a product never lists the product the visitor is on, whatever its source, and still prints its full configured count (the product is left out in the query, before the limit). The
 * home page has no current product: the same carousel lists it. «Подобни продукти» keeps excluding it (the same rule in CatalogReader::homeProducts).
 *
 * There is no «manual selection» source in the product carousel (sources: newest, featured, category, season, tag, brand, collection), so no manual test.
 */
class ProductCarouselExcludesCurrentTest extends TestCase
{
    use BuildsShippingZones;
    use BuildsStorefrontCatalog;
    use RefreshDatabase;

    private const COUNT = 8;

    protected function setUp(): void
    {
        parent::setUp();

        SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest = false;
        $this->withoutVite();
        app()->setLocale('en');
        config(['app.url' => 'https://shop.test', 'app.name' => 'Raf Shop']);
        $this->fakePublicDiskWithUrl('https://cdn.test/storage');
        $this->seedPricing();
        $this->makeCategory(2, 'Dresses', 'dresses');
        $this->makeBrand(1, 'Acme', 'acme');

        // twelve visible products in Dresses, all Acme: more than the count, so leaving one out still leaves a full carousel
        foreach (range(1, 12) as $id) {
            $this->makeProduct($id, ['name' => "P{$id}", 'slug' => "p{$id}", 'price' => '10.00', 'stock' => 3, 'brand' => 1, 'categories' => [2], 'timeline' => sprintf('2026-01-%02d 10:00:00', $id)]);
        }
    }

    /** @return array<string, mixed> */
    private function carousel(string $source, ?int $entity): array
    {
        return ['kind' => 'products', 'source' => $source, 'entity' => $entity, 'count' => (string) self::COUNT, 'sort' => 'newest', 'arrows' => true, 'label' => ''];
    }

    private function publishBelow(string $source, ?int $entity): void
    {
        [$clean, $errors] = BelowSlots::validate(['slots' => [['type' => 'carousel', 'heading' => '', 'settings' => $this->carousel($source, $entity)]]]);
        $this->assertSame([], $errors, json_encode($errors));
        BelowStore::publish($clean);
        $this->app->forgetScopedInstances();
    }

    /** @return list<int> */
    private function ids(string $html): array
    {
        preg_match_all('/data-product-id="(\d+)"/', $html, $m);

        return array_map('intval', $m[1]);
    }

    /** @return list<int> the products inside the slots below the product */
    private function below(string $url): array
    {
        $this->app->forgetScopedInstances();
        $html = $this->get($url)->assertOk()->getContent();

        return preg_match('#<div class="sf-below">(.*)</div>\s*</article>#s', $html, $m) ? $this->ids($m[1]) : [];
    }

    /** @return array<string, array{string, int|null}> */
    public static function sources(): array
    {
        return ['category' => ['category', 2], 'brand' => ['brand', 1], 'newest' => ['newest', null]];
    }

    /** ★ the current product is not in the carousel and the carousel is still full, on the product that would be in it AND on one that would not */
    #[\PHPUnit\Framework\Attributes\DataProvider('sources')]
    public function test_the_current_product_is_left_out_and_the_count_is_full(string $source, ?int $entity): void
    {
        $this->publishBelow($source, $entity);

        foreach ([12, 11, 1] as $current) {
            $ids = $this->below("/product/p{$current}");

            $this->assertNotContains($current, $ids, "{$source} on p{$current}");
            $this->assertCount(self::COUNT, $ids, "{$source} on p{$current}");
            $this->assertSame($ids, array_values(array_unique($ids)));
        }

        // the newest eight of the twelve are 12..5: on p12 the carousel is 11..4
        $this->assertSame([11, 10, 9, 8, 7, 6, 5, 4], $this->below('/product/p12'));
    }

    /** ★ the same carousel on the home page lists every product: there is no current product */
    #[\PHPUnit\Framework\Attributes\DataProvider('sources')]
    public function test_the_home_page_still_lists_the_product(string $source, ?int $entity): void
    {
        [$clean, $errors] = HomeValidator::validate(['spacing' => '32', 'sections' => [['type' => 'carousel', 'settings' => $this->carousel($source, $entity)]]]);
        $this->assertSame([], $errors, json_encode($errors));
        HomeDrafts::publish($clean);
        $this->app->forgetScopedInstances();

        $this->assertSame([12, 11, 10, 9, 8, 7, 6, 5], $this->ids($this->get('/')->assertOk()->getContent()));
    }

    /** ★ «Подобни продукти» still leaves the current product out, through the same rule */
    public function test_similar_products_still_leave_the_current_product_out(): void
    {
        $this->publishBelow('similar', null);

        $ids = $this->below('/product/p12');

        $this->assertNotContains(12, $ids);
        $this->assertCount(self::COUNT, $ids);
    }
}
