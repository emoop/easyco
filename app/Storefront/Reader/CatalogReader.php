<?php

namespace App\Storefront\Reader;

use App\Services\CatalogScopeResolver;
use App\Services\Quantities;
use App\Services\SellabilityMode;
use App\Services\SellabilityPolicy;
use App\Settings\StoreTimezone;
use App\Storefront\Appearance\StorefrontAppearance;
use App\Storefront\Badges\BadgeResolver;
use App\Storefront\Badges\BadgeSet;
use App\Storefront\Badges\CustomBadgeMatcher;
use App\Storefront\Conditions\ProductConditions;
use App\Storefront\Conditions\ProductContext;
use App\Storefront\Exceptions\ListingOptionNotAvailable;
use App\Storefront\Filters\FilterConstraint;
use App\Storefront\ReadModels\Breadcrumb;
use App\Storefront\ReadModels\CatalogSubjectKind;
use App\Storefront\ReadModels\CategoryNode;
use App\Storefront\ReadModels\CategoryPage;
use App\Storefront\ReadModels\GalleryItem;
use App\Storefront\ReadModels\ImageSet;
use App\Storefront\ReadModels\ListingPage;
use App\Storefront\ReadModels\ListingQuery;
use App\Storefront\ReadModels\ListingScope;
use App\Storefront\ReadModels\ListingSort;
use App\Storefront\ReadModels\PriceBlock;
use App\Storefront\ReadModels\ProductCard;
use App\Storefront\ReadModels\ProductPage;
use App\Storefront\ReadModels\VariationView;
use App\Storefront\Url\StorefrontUrls;
use App\Storefront\Visibility\StorefrontVisibility;
use EasyCo\Catalog\Enums\ProductType;
use EasyCo\Catalog\Persistence\Eloquent\ProductModel;
use EasyCo\Catalog\Persistence\Eloquent\VariationModel;
use EasyCo\Inventory\Persistence\Eloquent\StockLevelModel;
use EasyCo\Media\Enums\MediaType;
use EasyCo\Media\Enums\ProcessingStatus;
use EasyCo\Media\Persistence\Eloquent\MediaAssetModel;
use EasyCo\Pricing\Contracts\PriceContext;
use EasyCo\Pricing\Contracts\PriceQuote;
use EasyCo\Pricing\Contracts\PriceRangeResolver;
use EasyCo\Pricing\DefaultCurrency;
use EasyCo\Pricing\PriceRange;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The storefront's read layer (storefront-design.md §2.3): the product page, a category page, a listing page and the
 * category tree, as immutable read models. NO routes, views, controllers or caching live here (S2/S4); the sandbox is
 * untouched.
 *
 * ONE RULE for what is visible: StorefrontVisibility. Every read below goes through it.
 *
 * QUERY BUDGET (§2.5), pinned by tests with 5 and with 24 products, and EQUAL for both: one query per concern per
 * page, never per row.
 *   listing:        category structure (2, only for a category scope) + page rows (1) + brand eager load (1)
 *                   + count (1) + the page's assets (1) + shown variations (1) + stock (1) + prices (CatalogScopeResolver + PriceRangeResolver, for the SHOWN variations only)
 *   product page:   product (1) + brand (1) + shown variations (1) + their attribute values (1) + stock (1) + prices
 *                   (CatalogScopeResolver + PriceRangeResolver) + gallery with variants (1) + the product's categories
 *                   (1) + category structure (2)
 *   category tree:  2 (CategoryIndex)
 *
 * A slug or path that is not acceptable (StorefrontUrls) returns null WITHOUT a query. Lookups are parameter-bound.
 * CASE: the product lookup follows the database collation (case- and accent-insensitive on MySQL utf8mb4_unicode_ci,
 * case-sensitive on SQLite); the returned model always carries the stored slug and its canonical url, so a caller can
 * redirect a differently-cased request. The category lookup lower-cases both sides (slugs are stored lower-case).
 *
 * Domain facts read through domain-shaped code: `purchasable` is SellabilityPolicy's answer for a variation the page already shows, the same rule as
 * Variation::isEffectivelyPurchasable() (pinned against the domain method by a test); prices come from the existing batched Pricing resolvers.
 *
 * Scoped: the memoised CategoryIndex lives for one request (a worker resets scoped instances between requests).
 */
#[Scoped]
final class CatalogReader
{
    public function __construct(
        private readonly StorefrontVisibility $visibility,
        private readonly CategoryIndex $categories,
        private readonly StorefrontUrls $urls,
        private readonly ImageSetBuilder $images,
        private readonly CatalogScopeResolver $scopeResolver,
        private readonly PriceRangeResolver $priceResolver,
        private readonly SellabilityPolicy $sellability,
    ) {
    }

    // ================================================================== product page

    public function product(string $slug): ?ProductPage
    {
        if (! $this->urls->isValidSlug($slug)) {
            return null;
        }

        // VAL-4a.3: REACHABLE, not LISTED: a hidden product's page opens by its link
        $product = $this->visibility->reachable(ProductModel::query())
            ->where('catalog_products.slug', $slug)
            // status, visibility and deleted_at: for the LISTED predicate below
            ->select(['id', 'type', 'name', 'slug', 'short_description', 'description', 'brand_id', 'base_sku', 'season_id', 'created_at', 'status', 'catalog_visibility', 'deleted_at'])
            ->with('brand:id,name,slug')
            ->first();

        if ($product === null) {
            return null;
        }

        $productId = (int) $product->id;

        // P8b: the keys of the product page: the product, its brand and season (printed on the page)
        $keys = app(\App\Storefront\Cache\SurrogateKeys::class)->product($productId);
        $product->brand_id === null || $keys->brand((int) $product->brand_id);
        $product->season_id === null || $keys->season((int) $product->season_id);

        $variations = $this->visibility->variations(VariationModel::query())
            ->where('catalog_variations.product_id', $productId)
            ->orderBy('catalog_variations.sort_order')
            ->orderBy('catalog_variations.id')
            ->get(['catalog_variations.id', 'catalog_variations.sku', 'catalog_variations.status', 'catalog_variations.'.SellabilityPolicy::FLAG_COLUMN]);

        $variationIds = $variations->map(fn (VariationModel $v): string => (string) $v->id)->all();

        $attributeRows = $variationIds === [] || $product->type !== ProductType::VARIABLE->value
            ? []
            : DB::table('catalog_variation_attribute_values as vav')
                ->join('catalog_attribute_definitions as def', 'def.id', '=', 'vav.attribute_definition_id')
                ->join('catalog_attribute_values as val', 'val.id', '=', 'vav.attribute_value_id')
                ->whereIn('vav.variation_id', $variationIds)
                ->orderBy('def.id')
                ->orderBy('val.sort_order')
                ->orderBy('val.id')
                ->get(['vav.variation_id', 'def.id as definition_id', 'def.name as definition_name', 'def.display_type as display_type', 'val.value as value', 'val.colour as colour'])
                ->all();

        $stock = $this->stockByVariation($variationIds);
        $quotes = $this->quotesByVariation($variationIds);

        // VAL-4a.2: every shown variation is on the page (an unpurchasable one as an option that cannot be taken); only those that COUNT make the product's price, availability and badges
        $countingIds = $variations->filter(fn (VariationModel $v): bool => $this->sellability->countsOnShownPage($v))->map(fn (VariationModel $v): string => (string) $v->id)->values()->all();
        $countingStock = array_intersect_key($stock, array_flip($countingIds));

        $attributesOf = [];
        $optionValues = [];
        $optionNames = [];
        $optionDisplayType = [];
        $optionColours = [];

        foreach ($attributeRows as $row) {
            $attributesOf[(string) $row->variation_id][] = ['name' => (string) $row->definition_name, 'value' => (string) $row->value];
            $optionNames[(int) $row->definition_id] = (string) $row->definition_name;
            $optionValues[(int) $row->definition_id][(string) $row->value] = true;
            $optionDisplayType[(int) $row->definition_id] = (string) $row->display_type;
            $optionColours[(int) $row->definition_id][(string) $row->value] = $row->colour === null ? null : (string) $row->colour;
        }

        $options = [];
        $optionDisplay = [];

        foreach ($optionNames as $definitionId => $name) {
            $options[] = ['name' => $name, 'values' => array_map('strval', array_keys($optionValues[$definitionId]))];
            // AT-1: the colour is exposed only while the attribute is shown as colour
            $type = $optionDisplayType[$definitionId];
            $optionDisplay[] = ['id' => $definitionId, 'name' => $name, 'displayType' => $type, 'colours' => $type === 'swatch' ? $optionColours[$definitionId] : []];
        }

        $views = [];

        foreach ($variations as $variation) {
            $id = (string) $variation->id;
            $attributes = $attributesOf[$id] ?? [];

            $views[] = new VariationView(
                id: $id,
                sku: $variation->sku === null ? null : (string) $variation->sku,
                label: implode(' / ', array_column($attributes, 'value')),
                attributes: $attributes,
                price: $this->productPrice([$id], $quotes, $stock),
                inStock: ($stock[$id] ?? 0) > 0,
                purchasable: $this->sellability->countsOnShownPage($variation),
                // DRIBNI-3: the same cap as the cart's (Quantities::CART_LINE_MAX), not a second 99
                maxQuantity: min(Quantities::CART_LINE_MAX, $stock[$id] ?? 0),
            );
        }

        $gallery = $this->gallery($productId, (string) $product->name);
        $price = $this->productPrice($countingIds, $quotes, $stock);

        // P7-3: the conditions context of the page is built HERE (from what the page already has), so the badges' custom conditions and the HTML blocks / sections share ONE instance; nothing is read until a predicate asks
        $context = new ProductContext($productId, array_map('intval', $variationIds), $price, $product->brand_id === null ? null : (int) $product->brand_id);
        $context->knowSeason($product->season_id === null ? null : (int) $product->season_id);

        return new ProductPage(
            id: (string) $productId,
            slug: (string) $product->slug,
            url: $this->urls->product((string) $product->slug),
            name: (string) $product->name,
            type: (string) $product->type,
            shortDescription: $product->short_description === null ? null : (string) $product->short_description,
            description: $product->description === null ? null : (string) $product->description,
            brand: $this->brandOf($product),
            breadcrumbs: $this->productBreadcrumbs($productId, (string) $product->name, (string) $product->slug),
            images: $gallery['images'],
            price: $price,
            inStock: array_filter($countingStock, fn (int $quantity): bool => $quantity > 0) !== [],
            options: $options,
            variations: $views,
            badges: $this->pageBadges($product, $price, $countingStock, $context),
            gallery: $gallery['items'],
            sku: $product->base_sku === null || trim((string) $product->base_sku) === '' ? null : (string) $product->base_sku,
            optionDisplay: $optionDisplay,
            brandId: $product->brand_id === null ? null : (int) $product->brand_id,
            context: $context,
            hidden: ! $this->visibility->isProductListed($product),
        );
    }

    /**
     * P7-3: the badges of the PRODUCT page: the same set, the same resolver and the same facts as the card's (the price block the page prints, the total stock of the shown variations, the store-local creation day, the cached
     * free-shipping threshold against the page's LOWEST price) and, for a custom badge, the page's own conditions context. Decided for the product, never for a chosen variation. [] while nothing is switched on: no
     * time zone, no cache and no condition is read.
     *
     * @param  array<string, int>  $stock  quantity by variation id, of the variations that count
     * @return list<\App\Storefront\ReadModels\Badge>
     */
    private function pageBadges(ProductModel $product, ?PriceBlock $price, array $stock, ProductContext $context): array
    {
        $badgeSet = app(StorefrontAppearance::class)->badgeSet();

        if ($badgeSet === []) {
            return [];
        }

        $store = app(StoreTimezone::class);
        $created = $product->getAttribute('created_at');
        $matches = [];

        foreach ($badgeSet[BadgeSet::CUSTOM] ?? [] as $row) {
            ProductConditions::matches($context, (array) $row['conditions']) && $matches[(string) $row['id']] = true;
        }

        return BadgeResolver::resolve(
            $badgeSet,
            $price,
            array_sum($stock),
            $created instanceof \DateTimeInterface ? $store->dayOf(\DateTimeImmutable::createFromInterface($created)) : null,
            isset($badgeSet[BadgeSet::NEW]) ? $store->today() : '',
            isset($badgeSet[BadgeSet::FREE_SHIPPING]) ? app(\App\Services\FreeShippingThreshold::class)->current() : null,
            $matches,
        );
    }

    // ================================================================== categories

    /** @return list<CategoryNode> */
    public function categoryTree(): array
    {
        return $this->categories->tree();
    }

    /** Resolves by the LAST segment (slugs are globally unique); the page carries the CANONICAL path. */
    public function category(string $path): ?CategoryPage
    {
        $segments = $this->urls->pathSegments($path);

        if ($segments === null) {
            return null;
        }

        $id = $this->categories->shownIdBySlug($segments[count($segments) - 1]);

        if ($id === null) {
            return null;
        }

        $row = $this->categories->row($id);
        $canonical = $this->categories->path($id);

        return new CategoryPage(
            id: (string) $id,
            name: $row['name'],
            slug: $row['slug'],
            path: $canonical,
            url: $this->urls->category($canonical),
            productCount: $this->categories->productCount($id),
            breadcrumbs: $this->categories->breadcrumbs($id),
            children: $this->categories->shownChildren($id),
            headerBlockId: $row['header_block_id'] ?? null,
        );
    }

    /**
     * P2: a brand, a season or a tag as the SUBJECT of a listing page, in the shape the listing view already prints for a category (CategoryPage: no children, no banner). The slug is looked up in its table
     * (unique); a slug outside the URL alphabet is refused before any query, an unknown one is null (the storefront's 404). One indexed read. The breadcrumb's parent step is plain text (no index page exists):
     * its url is ''.
     */
    public function subject(ListingScope $scope, string $slug): ?CategoryPage
    {
        // P6e-2: the kind, its table and its url prefix come from the registry. A GATED kind (the collection) carries its switch INSIDE this one statement (`and exists (select 1 from site_settings …)`): while
        // it is off the lookup finds nothing, so the page is the storefront's 404 at the cost of the ordinary missing-slug lookup
        $kind = CatalogSubjectKind::fromScope($scope);

        if ($kind === null || ! $this->urls->isValidSlug($slug)) {
            return null;
        }

        $row = $kind->gated(DB::table($kind->table())->where('slug', $slug))->first(['id', 'name', 'slug']);

        if ($row === null) {
            return null;
        }

        $url = $this->urls->subject($kind, (string) $row->slug);

        return new CategoryPage(
            id: (string) $row->id,
            name: (string) $row->name,
            slug: (string) $row->slug,
            path: (string) $row->slug,
            url: $url,
            productCount: 0,
            breadcrumbs: [new Breadcrumb((string) __($kind->crumbKey()), ''), new Breadcrumb((string) $row->name, $url)],
            children: [],
        );
    }

    /**
     * P3: the quick-navigation cloud of a listing page's title. A category: its shown sub-categories (the category index is already loaded for the menu: no query of its own). A brand, season or tag: the categories
     * that hold VISIBLE products of it (a hidden, draft or archived product brings no category in): ONE grouped read over the visible (category, product) pairs. At most `$max` links, by the number of visible
     * products (most first), then by name. Names are plain text (the view escapes them).
     *
     * @return list<array{name: string, url: string}>
     */
    public function cloud(ListingScope $scope, int $id, int $max = 12): array
    {
        $rows = [];

        if ($scope === ListingScope::CATEGORY) {
            foreach ($this->categories->shownChildren($id) as $node) {
                $rows[] = ['name' => $node->name, 'url' => $node->url, 'n' => $node->productCount, 'id' => (int) $node->id];
            }
        } else {
            $pairs = $this->visibility->availableOnly($this->visibility->visibleCategoryPairs())
                ->select('catalog_product_categories.category_id')
                ->selectRaw('count(distinct catalog_product_categories.product_id) as n')
                ->groupBy('catalog_product_categories.category_id');

            // P6e-2: the same constraint the listing's scope uses (registry)
            CatalogSubjectKind::fromScope($scope)?->constrainScope($pairs, $id);

            foreach ($pairs->get() as $pair) {
                $category = $this->categories->row((int) $pair->category_id);

                $category === null || $rows[] = ['name' => (string) $category['name'], 'url' => $this->urls->category($this->categories->path((int) $pair->category_id)), 'n' => (int) $pair->n, 'id' => (int) $pair->category_id];
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$b['n'], mb_strtolower($a['name'], 'UTF-8'), $a['id']] <=> [$a['n'], mb_strtolower($b['name'], 'UTF-8'), $b['id']]);

        return array_map(static fn (array $row): array => ['name' => $row['name'], 'url' => $row['url']], array_slice($rows, 0, max(0, $max)));
    }

    // ================================================================== sitemap (SEO-1)

    /** SEO-1: how many products the sitemap lists: the visible ones (the rule of the product PAGE, so a sold-out product stays listed). One statement. */
    public function sitemapProductCount(): int
    {
        return $this->visibility->products(ProductModel::query())->count();
    }

    /**
     * SEO-1: one chunk of the sitemap's products by id: the canonical path, `updated_at` and the main picture's largest stored size (an absolute url), in TWO statements whatever the chunk size
     * (the product page with its first usable image id as a sub-select, then the assets of that chunk).
     *
     * @return list<array{url: string, updated_at: mixed, image: ?string}>
     */
    public function sitemapProducts(int $offset, int $limit): array
    {
        $products = $this->visibility->products(ProductModel::query())
            ->select(['catalog_products.id', 'catalog_products.slug', 'catalog_products.updated_at'])
            ->addSelect(['first_media_id' => self::firstImageIdSubquery()])
            ->orderBy('catalog_products.id')
            ->offset($offset)
            ->limit($limit)
            ->get();

        $mediaIds = $products->pluck('first_media_id')->filter()->unique()->values()->all();
        $assets = $mediaIds === [] ? collect() : MediaAssetModel::query()->whereIn('id', $mediaIds)->get()->keyBy('id');
        $rows = [];

        foreach ($products as $product) {
            $asset = $assets[$product->getAttribute('first_media_id')] ?? null;
            $set = $asset === null ? null : $this->images->build($asset, '', '');

            $rows[] = ['url' => $this->urls->product((string) $product->slug), 'updated_at' => $product->updated_at, 'image' => $set === null ? null : \App\Storefront\Seo\SeoImage::largest($set)];
        }

        return $rows;
    }
    // ================================================================== listing

    /**
     * @throws ListingOptionNotAvailable for a price FILTER (the price SORT is served by the stored `price_from_minor`)
     */
    public function listing(ListingQuery $query, array $filters = [], ?string $cardSizes = null): ListingPage
    {
        if ($query->hasPriceFilter()) {
            throw new ListingOptionNotAvailable('Price filtering is not available yet.');
        }

        $products = $this->listingProducts($query, $filters);

        $paginator = $products->paginate($query->perPage->value, ['*'], 'page', $query->page);

        return new ListingPage(
            query: $query->toArray(),
            items: $this->cards($paginator->items(), $cardSizes ?? ImageSetBuilder::SIZES_CARD),
            page: $paginator->currentPage(),
            perPage: $paginator->perPage(),
            total: $paginator->total(),
            lastPage: $paginator->lastPage(),
            facets: [],
            hasFilterable: self::hasFilterable($paginator->items()[0] ?? null),
        );
    }

    /**
     * SRCH-1: the cards for the ids a search engine returned (IN THEIR ORDER), through the SAME query and card read as a listing: visibility is checked again (an index may be stale, so a hidden
     * id is dropped), and the badges, prices, images and sold-out rules are the category page's. A fixed number of statements whatever the number of ids.
     *
     * @param  list<int>  $ids
     * @return list<ProductCard>
     */
    public function cardsForIds(array $ids, ?string $cardSizes = null): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = $this->listingProducts(ListingQuery::create(), [])->whereIn('catalog_products.id', $ids)->get()->keyBy('id');
        $ordered = [];

        foreach ($ids as $id) {
            isset($rows[$id]) && $ordered[] = $rows[$id];
        }

        return $this->cards($ordered, $cardSizes ?? ImageSetBuilder::SIZES_CARD);
    }

    /**
     * The query of a listing, shared by listing() and homeProducts(): the visible products with the card's columns (the two photos, the filter flags), the scope, the visitor's filters and the sort. No page, no
     * limit and no count: the caller adds what it needs.
     *
     * @param  array<int|string, list<int>>  $filters
     */
    private function listingProducts(ListingQuery $query, array $filters): \Illuminate\Database\Eloquent\Builder
    {
        // P6c: a LIST (listed(): visible AND, while the shop hides sold-out products, available); the product page and the direct lookups keep products()
        $products = $this->visibility->listed(ProductModel::query())
            ->select(['catalog_products.id', 'catalog_products.slug', 'catalog_products.name', 'catalog_products.brand_id', 'catalog_products.season_id', 'catalog_products.created_at'])
            ->addSelect(['first_media_id' => self::firstImageIdSubquery(), 'second_media_id' => self::secondImageIdSubquery()])
            // CT-3: «is there a filterable attribute?» rides on the page query (one uncorrelated scalar subquery), so a shop with no filters pays no query of its own for them
            ->addSelect(['has_filters' => DB::table('catalog_attribute_definitions')->selectRaw('1')->where('is_filterable', true)->limit(1)])
            ->with('brand:id,name,slug');

        // CT-4: the same scalar-subquery trick for the built-in filters (brand / season / tag): a shop with only brands still shows its filters, and none of it costs a query of its own. Which of them are SWITCHED ON is
        // decided when the filter list is composed (FilterCatalog::all), not here: this query reads no appearance setting
        // P6e-2: the kinds come from the registry; the collection's scalar carries its switch inside the subselect (no query, nothing when off)
        foreach (CatalogSubjectKind::filterOrder() as $kind) {
            $products->addSelect(['has_'.$kind->value.'_filter' => $kind->hasAnySubselect()]);
        }

        $this->applyScope($products, $query);
        // CT-3: the visitor's filters (attribute id => value ids, already resolved against the shop's own filters); none = today's query
        $filters === [] || FilterConstraint::apply($products, $filters);

        match ($query->sort) {
            ListingSort::NAME_ASC => $products->orderBy('catalog_products.name')->orderBy('catalog_products.id'),
            // P6a: the stored sort price; a product with NO price (NULL) is last in BOTH directions, then the newest, then the id: the order is total, so pages never overlap or skip. No query of its own.
            ListingSort::PRICE_ASC => $products->orderByRaw('catalog_products.price_from_minor IS NULL')->orderBy('catalog_products.price_from_minor')->orderByDesc('catalog_products.timeline_at')->orderByDesc('catalog_products.id'),
            ListingSort::PRICE_DESC => $products->orderByRaw('catalog_products.price_from_minor IS NULL')->orderByDesc('catalog_products.price_from_minor')->orderByDesc('catalog_products.timeline_at')->orderByDesc('catalog_products.id'),
            default => $products->orderByDesc('catalog_products.timeline_at')->orderByDesc('catalog_products.id'),
        };

        return $products;
    }

    /**
     * HP-4: the first `$limit` cards of a source for the home page's product grid: `newest`, or the products of ONE category (with its shown descendants, as the category page), brand, tag or season. The SAME
     * query and the SAME card read as listing() (visibility, in-stock rule, batched assets / variations / stock / prices), but no page and no count query. An unknown source, a missing entity, a category that
     * is not shown: no cards. `$excludeProductId`: the product page's own product, never in the list. `$sort` is one of the storefront's offered sorts (anything else is `newest`).
     *
     * @return list<ProductCard>
     */
    public function homeProducts(string $kind, ?int $entity, string $sort, int $limit, string $sizes, ?ListingScope $subject = null, ?int $subjectId = null, ?int $excludeProductId = null): array
    {
        // P3: `current` = the products of the PAGE's own category / brand / season / tag, read through the same sources below (the home page passes no subject: nothing)
        if ($kind === 'current') {
            if ($subject === null || $subjectId === null || $subjectId < 1) {
                return [];
            }

            $kind = $subject->value;
            $entity = $subjectId;
        }

        // P4: `similar` = the products of the same category as the PAGE's product (`$subjectId` = the product id), without that product: one category read (the product's own categories), then the category's listing
        // a PRODUCT page passes its own product id as `$excludeProductId`: that product is left out of EVERY source (`similar` sets the same id below), in the query and BEFORE the limit, so the list keeps its full
        // count. Every other page passes nothing: nothing is left out.
        $exclude = $excludeProductId !== null && $excludeProductId > 0 ? $excludeProductId : null;

        if ($kind === 'similar') {
            $category = $subjectId === null || $subjectId < 1 ? null : $this->similarCategory($subjectId);

            if ($category === null) {
                return [];
            }

            $exclude = $subjectId;
            $kind = 'category';
            $entity = $category;
        }

        if ($kind !== 'newest' && $kind !== 'featured' && ($entity === null || $entity < 1)) {
            return [];
        }

        [$scope, $filters] = match ($kind) {
            'newest', 'featured' => [ListingScope::ALL, []],
            'category' => [ListingScope::CATEGORY, []],
            'brand' => [ListingScope::BRAND, []],
            'tag' => [ListingScope::TAG, []],
            // P6e-2: the `current` source of a collection page's bottom slot; P6e-3: and the explicit `collection` source of a grid / carousel (gated below)
            'collection' => [ListingScope::COLLECTION, []],
            'season' => [ListingScope::ALL, ['season' => [$entity]]],
            default => [null, []],
        };

        if ($scope === null) {
            return [];
        }

        $order = ListingSort::tryFrom($sort);
        $order = $order !== null && in_array($order, ListingSort::homeGridOptions(), true) ? $order : ListingSort::NEWEST;
        $query = ListingQuery::create($scope, $scope === ListingScope::ALL ? null : $entity, $order);

        $products = $this->listingProducts($query, $filters);
        $kind === 'featured' && $products->where('catalog_products.is_featured', true);
        // P6e-3: the switch rides INSIDE this statement (no query of its own): while the collections are OFF a collection source finds nothing, so the grid / carousel prints nothing
        $kind === 'collection' && CatalogSubjectKind::COLLECTION->gated($products);
        $exclude === null || $products->where('catalog_products.id', '!=', $exclude);

        return $this->cards($products->limit(max(1, min(24, $limit)))->get()->all(), $sizes);
    }

    /**
     * P4: the category a product's «Подобни продукти» come from. A product has many categories and no primary one: the SHOWN category with the fewest visible products (the most specific), a tie to the smallest
     * id. ONE query (the product's category ids); the counts are the category index's, already loaded.
     */
    private function similarCategory(int $productId): ?int
    {
        $best = null;

        foreach (DB::table('catalog_product_categories')->where('product_id', $productId)->pluck('category_id') as $id) {
            $id = (int) $id;

            if (! $this->categories->isShown($id)) {
                continue;
            }

            $key = [$this->categories->productCount($id), $id];

            if ($best === null || $key < $best[0]) {
                $best = [$key, $id];
            }
        }

        return $best[1] ?? null;
    }

    /** CT-3 / CT-4: does the shop have a filterable attribute, or at least one brand / season / tag? Read from the first card of the page (an empty page: no). */
    private static function hasFilterable(?ProductModel $first): bool
    {
        if ($first === null) {
            return false;
        }

        foreach (['has_filters', ...array_map(static fn (CatalogSubjectKind $kind): string => 'has_'.$kind->value.'_filter', CatalogSubjectKind::filterOrder())] as $column) {
            if ($first->getAttribute($column) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * CT-3: the ids of the values of ONE filter that give at least one product in this listing TOGETHER with the choices of the OTHER filters (this filter's own choices never narrow its own list). ONE
     * query: the union of the variation-level values (on a shown, in-stock variation that also satisfies the other variation-level filters) and the product-level values of the products that match
     * the other filters. Descendant categories, visibility and the «same variation» rule are those of listing().
     *
     * CT-4: for a built-in (`brand` | `season` | `tag`) the ids that give products among the visible products of the category that match the OTHER filters (the same visibility and scope as the listing; product-level
     * facts, so no variation or stock rule): ONE indexed query.
     *
     * @param  array<int|string, list<int>>  $filters  the whole selection
     * @return list<int>
     */
    public function filterValueIds(ListingQuery $query, array $filters, int|string $attribute): array
    {
        if (is_string($attribute)) {
            return $this->builtinValueIds($query, $filters, $attribute);
        }

        $others = array_diff_key($filters, [$attribute => 1]);
        [$builtinOthers, $attributeOthers] = FilterConstraint::split($others);

        $onVariations = DB::table('catalog_variation_attribute_values as vv')
            ->join('catalog_variations as v', 'v.id', '=', 'vv.variation_id')
            ->join('catalog_products', 'catalog_products.id', '=', 'v.product_id')
            ->where('vv.attribute_definition_id', $attribute)
            ->select('vv.attribute_value_id');
        $this->visibility->listed($onVariations);
        $this->sellability->variations($onVariations, SellabilityMode::CATALOG, 'v');
        FilterConstraint::inStock($onVariations);
        $this->applyScope($onVariations, $query);
        FilterConstraint::onOneVariation($onVariations, $attributeOthers, 'catalog_products');
        FilterConstraint::builtin($onVariations, $builtinOthers);

        $onProducts = DB::table('catalog_product_attributes as pa')
            ->join('catalog_products', 'catalog_products.id', '=', 'pa.product_id')
            ->where('pa.attribute_definition_id', $attribute)
            ->where('pa.is_variation_axis', false)
            ->whereNotNull('pa.attribute_value_id')
            ->select('pa.attribute_value_id');
        $this->visibility->listed($onProducts);
        $this->applyScope($onProducts, $query);
        FilterConstraint::apply($onProducts, $others);

        return array_map('intval', $onVariations->union($onProducts)->pluck('attribute_value_id')->all());
    }

    /** @return list<int> */
    private function builtinValueIds(ListingQuery $query, array $filters, string $kind): array
    {
        $products = DB::table('catalog_products');
        $this->visibility->listed($products);
        $this->applyScope($products, $query);
        FilterConstraint::apply($products, $filters, $kind);

        // P6e-2: the facet of a subject kind is the registry's (a column's distinct ids, or the pivot's)
        $ids = CatalogSubjectKind::tryFrom($kind)?->facetIds($products) ?? collect();

        return array_map('intval', $ids->all());
    }

    // ================================================================== internals: listing

    private function applyScope($products, ListingQuery $query): void
    {
        if ($query->scope === ListingScope::CATEGORY) {
            $id = (int) $query->scopeId;
            $ids = $this->categories->isShown($id) ? $this->categories->selfAndDescendantIds($id) : [];

            $products->whereIn('catalog_products.id', DB::table('catalog_product_categories')->whereIn('category_id', $ids)->select('product_id'));
        } else {
            // P6e-2: brand | season | tag | collection (ALL: nothing)
            CatalogSubjectKind::fromScope($query->scope)?->constrainScope($products, (int) $query->scopeId);
        }
    }

    /**
     * The first customer-usable image of each product, as a correlated subquery INSIDE the page query (the same shape
     * as the sandbox's), but returning the media id so the page's assets can be loaded in ONE query afterwards.
     */
    public static function firstImageIdSubquery(): QueryBuilder
    {
        return self::usableImageIdSubquery(0);
    }

    /**
     * The SECOND customer-usable image of each product (PC-1): the same usable set and the same order as the first one,
     * one row further. A usable photo in position 2 is skipped like any other unusable one, so the second photo is the
     * second USABLE one. Same query as the first (no extra query per card).
     */
    private static function secondImageIdSubquery(): QueryBuilder
    {
        return self::usableImageIdSubquery(1);
    }

    /**
     * The media id of the usable image at `$position` (0 = first) of a product: an IMAGE that is READY and not missing
     * on disk (`missing_at`), in the merchant's order (sort_order, then media id). ONE rule for both photos.
     */
    private static function usableImageIdSubquery(int $position): QueryBuilder
    {
        $query = DB::table('catalog_product_media')
            ->join('catalog_media', 'catalog_media.id', '=', 'catalog_product_media.media_id')
            ->whereColumn('catalog_product_media.product_id', 'catalog_products.id');

        return self::usableMedia($query, [MediaType::IMAGE])
            ->orderBy('catalog_product_media.sort_order')
            ->orderBy('catalog_media.id')
            ->limit(1)
            ->offset($position)
            ->select('catalog_media.id');
    }

    /**
     * THE usable-media rule, for the cards' photos and the product page gallery alike: a file of one of `$types` that is READY and not missing
     * on disk (`missing_at`). Written once; both callers apply it to their own query.
     *
     * @template T of QueryBuilder|\Illuminate\Database\Eloquent\Builder
     * @param T $query
     * @param list<MediaType> $types
     * @return T
     */
    private static function usableMedia(QueryBuilder|\Illuminate\Database\Eloquent\Builder $query, array $types): QueryBuilder|\Illuminate\Database\Eloquent\Builder
    {
        return $query
            ->whereIn('catalog_media.type', array_map(fn (MediaType $type): string => $type->value, $types))
            ->where('catalog_media.processing_status', ProcessingStatus::READY->value)
            ->whereNull('catalog_media.missing_at');
    }
    /**
     * @param array<int, ProductModel> $products
     * @return list<ProductCard>
     */
    private function cards(array $products, string $sizes = ImageSetBuilder::SIZES_CARD): array
    {
        if ($products === []) {
            return [];
        }

        $productIds = array_map(fn (ProductModel $p): string => (string) $p->id, $products);
        // P8b: every card rendered on this page puts its product's key on it (pure PHP over the rows already loaded)
        app(\App\Storefront\Cache\SurrogateKeys::class)->add(...array_map(static fn (string $id): string => 'p'.$id, $productIds));
        $mediaIds = array_values(array_unique(array_filter(array_merge(
            array_map(fn (ProductModel $p) => $p->getAttribute('first_media_id'), $products),
            array_map(fn (ProductModel $p) => $p->getAttribute('second_media_id'), $products),
        ))));

        $assets = $mediaIds === [] ? collect() : MediaAssetModel::query()->whereIn('id', $mediaIds)->get()->keyBy('id');

        // VAL-4a.2: a card is made of the variations that COUNT only: its price, its sold-out state and its badges
        $shown = $this->sellability->variations(VariationModel::query(), SellabilityMode::CATALOG)
            ->whereIn('catalog_variations.product_id', $productIds)
            ->get(['catalog_variations.id', 'catalog_variations.product_id']);

        $variationIdsByProduct = [];

        foreach ($shown as $variation) {
            $variationIdsByProduct[(string) $variation->product_id][] = (string) $variation->id;
        }

        $stock = $this->stockByVariation(array_merge([], ...array_values($variationIdsByProduct)));
        $allVariationIds = array_merge([], ...array_values($variationIdsByProduct));
        $quotes = $this->quotesByVariation($allVariationIds);

        // P7-1: the badges. [] (the default: nothing is switched on) = this block costs nothing and the card is today's card; a set is resolved from facts the card already has (the price block, the stock map, created_at)
        $badgeSet = app(StorefrontAppearance::class)->badgeSet();
        $store = $badgeSet === [] ? null : app(StoreTimezone::class);
        $today = $store !== null && isset($badgeSet[BadgeSet::NEW]) ? $store->today() : '';
        // P7-2: «Безплатна доставка» reads the ONE cached threshold, and only when that badge is switched on (OFF never touches the cache)
        $freeShipping = isset($badgeSet[BadgeSet::FREE_SHIPPING]) ? app(\App\Services\FreeShippingThreshold::class)->current() : null;
        $prices = [];

        foreach ($products as $product) {
            $prices[(string) $product->id] = $this->productPrice($variationIdsByProduct[(string) $product->id] ?? [], $quotes, $stock);
        }

        // P7-2: the custom badges' conditions for ALL the products of the page together (CustomBadgeMatcher): nothing is read while no custom badge is enabled
        $custom = [];

        if ($badgeSet[BadgeSet::CUSTOM] ?? false) {
            $custom = CustomBadgeMatcher::match($badgeSet[BadgeSet::CUSTOM], array_map(fn (ProductModel $p): array => [
                'id' => (int) $p->id,
                'brandId' => $p->brand_id === null ? null : (int) $p->brand_id,
                'seasonId' => $p->getAttribute('season_id') === null ? null : (int) $p->getAttribute('season_id'),
                'price' => $prices[(string) $p->id],
            ], $products));
        }

        $cards = [];

        foreach ($products as $product) {
            $id = (string) $product->id;
            $mediaId = $product->getAttribute('first_media_id');
            $asset = $mediaId === null ? null : $assets->get($mediaId);
            $secondId = $product->getAttribute('second_media_id');
            $second = $secondId === null ? null : $assets->get($secondId);

            $price = $prices[$id];
            $created = $badgeSet === [] ? null : $product->getAttribute('created_at');

            $cards[] = new ProductCard(
                id: $id,
                slug: (string) $product->slug,
                url: $this->urls->product((string) $product->slug),
                name: (string) $product->name,
                brand: $this->brandOf($product),
                image: $asset === null ? null : $this->images->build($asset, (string) $product->name, $sizes),
                secondImage: $second === null ? null : $this->images->build($second, (string) $product->name, $sizes),
                price: $price,
                badges: $store === null ? [] : BadgeResolver::resolve(
                    $badgeSet,
                    $price,
                    array_sum(array_map(fn (string $variationId): int => $stock[$variationId] ?? 0, $variationIdsByProduct[$id] ?? [])),
                    $created instanceof \DateTimeInterface ? $store->dayOf(\DateTimeImmutable::createFromInterface($created)) : null,
                    $today,
                    $freeShipping,
                    $custom[(int) $product->id] ?? [],
                ),
                inStock: array_filter(
                    array_map(fn (string $variationId): int => $stock[$variationId] ?? 0, $variationIdsByProduct[$id] ?? []),
                    fn (int $quantity): bool => $quantity > 0,
                ) !== [],
            );
        }

        return $cards;
    }

    /**
     * ONE price rule for a card and a product page: the exact block of the quotes AvailablePriceRule picks among the product's variations that COUNT (SellabilityPolicy)
     * (P6a: the available ones, or all the priced ones when none is available; the same rule the stored sort price uses), or null when none is priced.
     *
     * @param list<string> $variationIds the product's variations that count
     * @param array<string, PriceQuote> $quotes quotes by variation id (any superset)
     * @param array<string, int> $stock quantity by variation id
     */
    private function productPrice(array $variationIds, array $quotes, array $stock): ?PriceBlock
    {
        $own = AvailablePriceRule::select($variationIds, $quotes, $stock);

        return $own === [] ? null : $this->priceBlock($own);
    }

    // ================================================================== internals: product page

    /**
     * The usable images (first = main) and the gallery items (usable images AND videos, in media order), from ONE query (assets carry their
     * variants). The usable rule is the card's own (usableMedia): a READY, not-missing file. `images` keep their historic alt text (the JSON
     * contract); the gallery items carry the alt of the gallery markup (the image's alt, else the product name + " — снимка N").
     *
     * @return array{images: list<ImageSet>, items: list<GalleryItem>}
     */
    private function gallery(int $productId, string $name): array
    {
        $query = MediaAssetModel::query()
            ->join('catalog_product_media', 'catalog_product_media.media_id', '=', 'catalog_media.id')
            ->where('catalog_product_media.product_id', $productId)
            ->orderBy('catalog_product_media.sort_order')
            ->orderBy('catalog_media.id');

        $assets = self::usableMedia($query, [MediaType::IMAGE, MediaType::VIDEO])->get(['catalog_media.*']);

        $images = [];
        $items = [];
        $position = 0;
        $imageIndex = 0;

        foreach ($assets as $asset) {
            if ($asset->type === MediaType::VIDEO->value) {
                $items[] = new GalleryItem(
                    kind: 'video',
                    videoUrl: $this->images->fileUrl($asset),
                    videoMime: (string) ($asset->mime ?? ''),
                );

                continue;
            }

            // the position among the IMAGES (a video does not count: the numbers of the alt texts are the photos')
            $position++;

            $set = $this->images->build($asset, $position === 1 ? $name : "{$name} — {$position}", ImageSetBuilder::SIZES_GALLERY);

            if ($set === null) {
                continue;
            }

            $images[] = $set;
            $big = $this->images->build($asset, $name.' — '.__('storefront.gallery_photo', ['n' => $position]), ImageSetBuilder::SIZES_GALLERY);
            $thumb = $set->srcset[0];
            $items[] = new GalleryItem(
                kind: 'image',
                imageIndex: $imageIndex++,
                image: $big,
                thumbUrl: $thumb['url'],
                thumbWidth: $thumb['width'],
                thumbHeight: max(1, (int) round($thumb['width'] * $set->height / $set->width)),
                largeUrl: $set->srcset[count($set->srcset) - 1]['url'],
            );
        }

        return ['images' => $images, 'items' => $items];
    }
    /** @return list<Breadcrumb> the deepest shown category's trail, then the product */
    private function productBreadcrumbs(int $productId, string $name, string $slug): array
    {
        $categoryIds = DB::table('catalog_product_categories')->where('product_id', $productId)->pluck('category_id')->map(fn ($id): int => (int) $id)->all();

        $best = null;
        $bestDepth = -1;

        foreach ($categoryIds as $id) {
            if (! $this->categories->isShown($id)) {
                continue;
            }

            $depth = $this->categories->depth($id);

            if ($depth > $bestDepth || ($depth === $bestDepth && $id < $best)) {
                $best = $id;
                $bestDepth = $depth;
            }
        }

        $crumbs = $best === null ? [] : $this->categories->breadcrumbs($best);
        // P8b: the categories of the breadcrumb (their names are on the page)
        if ($best !== null) {
            app(\App\Storefront\Cache\SurrogateKeys::class)->add(...array_map(static fn (int $id): string => 'c'.$id, [...$this->categories->ancestorIds($best), $best]));
        }
        $crumbs[] = new Breadcrumb($name, $this->urls->product($slug));

        return $crumbs;
    }

    // ================================================================== internals: shared

    /** @return array{name: string, slug: string}|null */
    private function brandOf(ProductModel $product): ?array
    {
        return $product->brand === null ? null : ['name' => (string) $product->brand->name, 'slug' => (string) $product->brand->slug];
    }

    /**
     * variation id => quantity, in ONE read. A variation with no stock row has no stock (0).
     *
     * @param list<string> $variationIds
     * @return array<string, int>
     */
    private function stockByVariation(array $variationIds): array
    {
        if ($variationIds === []) {
            return [];
        }

        $stock = [];

        foreach (StockLevelModel::query()->whereIn('variation_id', $variationIds)->get(['variation_id', 'quantity']) as $level) {
            $stock[(string) $level->variation_id] = (int) $level->quantity;
        }

        return $stock;
    }

    /**
     * variation id => PriceQuote for the given variations, through the existing batched resolvers (the same pair
     * ProductPriceRangeProvider uses): a variation with no price is simply absent.
     *
     * @param list<string> $variationIds
     * @return array<string, PriceQuote>
     */
    private function quotesByVariation(array $variationIds): array
    {
        if ($variationIds === []) {
            return [];
        }

        $contexts = [];

        foreach ($this->scopeResolver->forVariations($variationIds) as $variationId => $data) {
            $contexts[] = new PriceContext(
                priceableId: (string) $variationId,
                quantity: 1,
                currency: DefaultCurrency::get()->code(),
                productId: $data['productId'],
                matchingScopeReferenceIds: $data['matchingScopeReferenceIds'],
            );
        }

        return $contexts === [] ? [] : $this->priceResolver->resolveQuotes($contexts);
    }

    /**
     * The exact block of a set of quotes keyed by variation id (non-empty): lowest and highest final price.
     *
     * @param array<string, PriceQuote> $quotes
     */
    private function priceBlock(array $quotes): PriceBlock
    {
        $range = PriceRange::fromQuotes($quotes);
        $cheapest = $range->lowestFinalQuote();
        $finals = array_map(fn (PriceQuote $q): int => $q->final->gross()->minorValue(), $quotes);

        return new PriceBlock(
            fromMinor: $cheapest->final->gross()->minorValue(),
            toMinor: max($finals),
            currency: $cheapest->final->currency()->code(),
            regularFromMinor: $cheapest->isDiscounted() ? $cheapest->regular->gross()->minorValue() : null,
        );
    }
}
