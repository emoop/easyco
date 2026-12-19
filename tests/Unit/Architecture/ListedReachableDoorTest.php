<?php

namespace Tests\Unit\Architecture;

use Tests\TestCase;

/**
 * VAL-4a.3 (validation-architecture.md §3.2, «May this product be listed / does its page open»): both questions are answered by `App\Storefront\Visibility\StorefrontVisibility`.
 * No list source decides on `catalog_visibility` itself (it asks LISTED: products() / listed() / isProductListed()), and REACHABLE (reachable() / isProductReachable(), which
 * holds hidden products) is asked only where ONE product is asked for by name. What is pinned below stores, edits or watches the column, each with its reason. The persistence of
 * the column (`packages/{Domain}/src/Persistence`) is not looked at. The scanners are tested on their own.
 */
class ListedReachableDoorTest extends TestCase
{
    use ValueDoorSources;

    private const DOOR = 'app/Storefront/Visibility/StorefrontVisibility.php';

    /** file => the hits it may hold, and why. */
    private const DECIDES = [
        'app/Filament/Design/Zones/ProductPageZone.php' => 1, // the design screen's preview picks a sample product to draw
        'app/Filament/Resources/ProductResource.php' => 8, // the admin's field, column colour and list filter
        'app/Filament/Resources/ProductResource/Pages/CreateProduct.php' => 1, // the form's default
        'app/Filament/Resources/ProductResource/Pages/CreateVariableProduct.php' => 4, // the form's field and default
        'app/Filament/Resources/ProductResource/Pages/EditProduct.php' => 4, // the form's saved value and its change log
        'app/Filament/Resources/ProductResource/Pages/EditVariableProduct.php' => 7, // the field, the saved value and its change log
        'app/Sandbox/SandboxCatalogReader.php' => 2, // the developer sandbox keeps its own provisional rule
        'app/Services/DuplicateProduct.php' => 1, // copies the value
        'app/Storefront/Cache/CachePurgeListeners.php' => 1, // a CHANGE of it purges the index pages
        'app/Storefront/Cart/CartLineEnricher.php' => 1, // loads the column; the link is decided by isProductReachable()
        'app/Storefront/Home/HomeTilesListeners.php' => 1, // a CHANGE of it rebuilds the home tiles
        'app/Storefront/Menu/MenuRecompileListeners.php' => 2, // a CHANGE of it rebuilds the menus
        'app/Storefront/Reader/CatalogReader.php' => 1, // the product page loads the column; `hidden` is decided by isProductListed()
        'packages/EasyCo/Catalog/src/Product.php' => 1, // the domain's default for a new product
    ];

    /** file => the calls it may hold, and why. A LIST source never appears here. */
    private const ASKS_REACHABLE = [
        'app/Filament/Resources/ProductResource.php' => 2, // the admin's «view in store» link of ONE product
        'app/Storefront/Cart/CartLineEnricher.php' => 1, // the link of a line the customer already has
        'app/Storefront/Reader/CatalogReader.php' => 1, // the product page, by its slug
    ];

    /** @return array<string, int> */
    private function hitsOutsideTheDoor(callable $scan): array
    {
        return array_filter(
            $this->doorHits($scan),
            static fn (string $file): bool => $file !== self::DOOR && ! str_contains($file, '/src/Persistence/'),
            ARRAY_FILTER_USE_KEY,
        );
    }

    public function test_no_list_source_decides_on_the_visibility_column_itself(): void
    {
        $this->assertSame(
            self::DECIDES,
            $this->hitsOutsideTheDoor(static fn (string $source): array => ValueDoorScanner::listedDecision($source)),
            'a decision on catalog_visibility outside StorefrontVisibility: ask products() / listed() / isProductListed()',
        );
    }

    public function test_reachable_is_asked_only_for_one_product_by_name(): void
    {
        $this->assertSame(
            self::ASKS_REACHABLE,
            $this->hitsOutsideTheDoor(static fn (string $source): array => ValueDoorScanner::reachableAsked($source)),
            'REACHABLE holds hidden products: a list asks LISTED; a new single-product door is pinned here with its reason',
        );
    }

    // ---- the scanners ----

    public function test_the_scanners_find_each_way_around_the_door(): void
    {
        $source = <<<'PHP'
        <?php
        $a = $product->catalog_visibility === 'visible';
        $b = $product?->catalogVisibility();
        $c = $query->where('catalog_visibility', 'visible');
        $d = $query->where('p.catalog_visibility', 'hidden');
        $e = CatalogVisibility::VISIBLE;
        $f = \EasyCo\Catalog\Enums\CatalogVisibility::HIDDEN;
        $g = StorefrontVisibility::PRODUCT_VISIBILITY;
        PHP;

        $this->assertSame([
            '->catalog_visibility',
            '->catalogVisibility()',
            'the visibility column',
            'the visibility column',
            'CatalogVisibility::VISIBLE',
            'CatalogVisibility::HIDDEN',
            'PRODUCT_VISIBILITY',
        ], array_column(ValueDoorScanner::listedDecision($source), 'what'));

        $this->assertSame(['->reachable(', '->isProductReachable('], array_column(ValueDoorScanner::reachableAsked('<?php $v->reachable($q); $v?->isProductReachable($p);'), 'what'));
    }

    public function test_the_scanners_leave_the_allowed_forms_alone(): void
    {
        $source = <<<'PHP'
        <?php
        // ->where('catalog_visibility', 'visible') in a comment is not code
        $a = $data['catalog_visibility'] ?? null;
        $b = ['catalog_visibility' => 'hidden'];
        $c = Select::make('catalog_visibility')->label(__('products.fields.catalog_visibility'));
        $d = $visibility->products($query);
        $e = $visibility->listed($query);
        $product->setCatalogVisibility(CatalogVisibility::from($value));
        $f = function reachable(): void {};
        PHP;

        $this->assertSame([], ValueDoorScanner::listedDecision($source));
        $this->assertSame([], ValueDoorScanner::reachableAsked($source));
    }
}
