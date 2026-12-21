<?php

namespace App\Services\PriceSort;

use EasyCo\Inventory\Contracts\StockLevelRepository;
use EasyCo\Inventory\StockLevel;
use Illuminate\Support\Facades\DB;

/**
 * P6a: the stock part of the fast path. A stock level is written by atomic increment / decrement (no Eloquent event), so this app-layer decorator of StockLevelRepository (registered in AppServiceProvider with
 * `extend()`; the Inventory package is untouched) queues a refresh of the variation's product whenever a stock change can change what is AVAILABLE:
 *
 *  - save() (StockAdjuster's absolute set: the API, a new product): always;
 *  - setIfQuantityIs() (StockAdjuster's compare-and-swap: the admin edit forms, the API with expected_quantity): when it wrote;
 *  - decrease() (checkout): only when it takes the stock to zero or below, i.e. the variation just became unavailable;
 *  - increase() (a return, a restock): only when the stock was zero, i.e. the variation just became available.
 * decrease() / increase() read the quantity once before the write (one cheap primary-key query); a change that does not cross zero costs nothing else. The nightly pass repairs anything missed.
 */
final class StockRefreshingRepository implements StockLevelRepository
{
    public function __construct(
        private readonly StockLevelRepository $inner,
        private readonly SortPriceRefreshDispatcher $refresh,
    ) {
    }

    public function save(StockLevel $stockLevel): void
    {
        $this->inner->save($stockLevel);
        // P8b: the product's page shows its stock (`p{id}` only; the product rule follows from the refresh when the price / availability changes)
        app(\App\Storefront\Cache\CachePurgeCollector::class)->addVariations([$stockLevel->variationId()]);
        $this->refreshProductOf($stockLevel->variationId());
    }

    public function findByVariationId(string $variationId): StockLevel
    {
        return $this->inner->findByVariationId($variationId);
    }

    public function decrease(string $variationId, int $amount): void
    {
        $before = $this->inner->findByVariationId($variationId)->quantity();

        $this->inner->decrease($variationId, $amount);
        app(\App\Storefront\Cache\CachePurgeCollector::class)->addVariations([$variationId]);

        if ($before - $amount <= 0) {
            // P8b: the variation just became unavailable: the whole product rule (listings, home, sitemap)
            app(\App\Storefront\Cache\CachePurgeCollector::class)->addVariationProducts([$variationId]);
            $this->refreshProductOf($variationId);
        }
    }

    public function increase(string $variationId, int $amount): void
    {
        $before = $this->inner->findByVariationId($variationId)->quantity();

        $this->inner->increase($variationId, $amount);
        app(\App\Storefront\Cache\CachePurgeCollector::class)->addVariations([$variationId]);

        if ($before <= 0) {
            app(\App\Storefront\Cache\CachePurgeCollector::class)->addVariationProducts([$variationId]);
            $this->refreshProductOf($variationId);
        }
    }

    /** VAL-1: the compare-and-swap of StockAdjuster::setIfUnchanged(); refreshes like save() does, and only when it really wrote. */
    public function setIfQuantityIs(string $variationId, int $expected, int $quantity): bool
    {
        $swapped = $this->inner->setIfQuantityIs($variationId, $expected, $quantity);

        if ($swapped && $quantity !== $expected) {
            app(\App\Storefront\Cache\CachePurgeCollector::class)->addVariations([$variationId]);
            $this->refreshProductOf($variationId);
        }

        return $swapped;
    }

    /**
     * VAL-4d.2: the rows of variations that are being deleted. Delegates and nothing else, as the raw deletes it replaces did: there is no stock
     * change to refresh a price for (the variation and its product row go in the same transaction), and the deleting caller purges the product's
     * pages itself (CachePurgeCollector::addProducts).
     */
    public function deleteForVariations(array $variationIds): int
    {
        return $this->inner->deleteForVariations($variationIds);
    }

    private function refreshProductOf(string $variationId): void
    {
        $productId = DB::table('catalog_variations')->where('id', $variationId)->value('product_id');

        $productId === null || $this->refresh->product($productId);
    }
}
