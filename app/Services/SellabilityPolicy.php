<?php

namespace App\Services;

use App\Storefront\Visibility\StorefrontVisibility;
use EasyCo\Catalog\Persistence\Eloquent\VariationModel;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * THE ONE answer to «can this variation be sold / does it count» (VAL-4a.2, validation-architecture.md §3.2; it replaces SEC-2's PurchasableVariations). Every place that sells, prices,
 * sorts or offers asks this class, so they cannot disagree.
 *
 * The rule, by {@see SellabilityMode}:
 *  - CART:    the product is ACTIVE and not deleted, and the variation is one the product page shows (`StorefrontVisibility::variations()`: not deleted, status active; a VARIABLE
 *             product's standard variation with `is_visible`; a SIMPLE product's universal one, whose `is_visible` is false by construction) AND `is_purchasable`;
 *  - CATALOG: the same variations (the caller has already restricted the products it lists);
 *  - ADMIN:   the product is ACTIVE and not deleted, the variation is not deleted, status active and `is_purchasable`.
 *
 * `catalog_visibility` is in no mode: a HIDDEN product is left out of listings by `StorefrontVisibility::products()` and is still sold by a direct link, POS or a phone order.
 * Price and stock are not part of it: each has its own refusal where it is checked.
 *
 * The SQL of the rule is written here only: {@see self::variations()} for a query on the variations, {@see self::productsAndVariations()} for one that also joins the products,
 * {@see self::countsOnShownPage()} for a row that is already known to be shown. One read for any number of ids; never one query per line.
 */
final class SellabilityPolicy
{
    /** The variation's own «may be sold» flag. A query that has to LOAD it (to ask {@see self::countsOnShownPage()} later) names it through this. */
    public const FLAG_COLUMN = 'is_purchasable';

    public function __construct(private readonly StorefrontVisibility $visibility)
    {
    }

    /**
     * Restrict a variations query (Eloquent or raw, on `catalog_variations` under the name `$table`) to the variations that count for `$mode`. The products are the caller's business.
     *
     * @template TQuery of EloquentBuilder|QueryBuilder
     *
     * @param TQuery $query
     * @return TQuery
     */
    public function variations(EloquentBuilder|QueryBuilder $query, SellabilityMode $mode, string $table = 'catalog_variations'): EloquentBuilder|QueryBuilder
    {
        $query = $mode === SellabilityMode::ADMIN
            ? $query->whereNull($table.'.deleted_at')->where($table.'.status', StorefrontVisibility::VARIATION_STATUS->value)
            : $this->visibility->variations($query, $table);

        return $query->where($table.'.'.self::FLAG_COLUMN, true);
    }

    /**
     * {@see self::variations()} plus the product's own state, for a query that already joins `catalog_products` (under the name `$products`): ACTIVE and not deleted.
     * A DRAFT or ARCHIVED product is not on sale whatever its variations say (Product::archive() and markAsDraft() do not cascade to them).
     *
     * @template TQuery of EloquentBuilder|QueryBuilder
     *
     * @param TQuery $query
     * @return TQuery
     */
    public function productsAndVariations(EloquentBuilder|QueryBuilder $query, SellabilityMode $mode, string $products = 'catalog_products', string $table = 'catalog_variations'): EloquentBuilder|QueryBuilder
    {
        $query->whereNull($products.'.deleted_at')->where($products.'.status', StorefrontVisibility::PRODUCT_STATUS->value);

        return $this->variations($query, $mode, $table);
    }

    public function allows(string|int $variationId, SellabilityMode $mode): bool
    {
        return $this->among([(string) $variationId], $mode) !== [];
    }

    /**
     * The subset of $variationIds that can be sold now, as strings. ONE read.
     *
     * @param  array<int, string|int>  $variationIds
     * @return array<int, string>
     */
    public function among(array $variationIds, SellabilityMode $mode): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('strval', $variationIds),
            static fn (string $id): bool => ctype_digit($id),
        )));

        if ($ids === []) {
            return [];
        }

        $query = DB::table('catalog_variations')
            ->join('catalog_products', 'catalog_products.id', '=', 'catalog_variations.product_id')
            ->whereIn('catalog_variations.id', $ids);

        return $this->productsAndVariations($query, $mode)
            ->pluck('catalog_variations.id')
            ->map(static fn ($id): string => (string) $id)
            ->all();
    }

    /**
     * The subset of $variationIds that can NOT be sold now (unknown ids included), in the given order.
     *
     * @param  array<int, string|int>  $variationIds
     * @return array<int, string>
     */
    public function refusedAmong(array $variationIds, SellabilityMode $mode): array
    {
        $allowed = array_flip($this->among($variationIds, $mode));

        return array_values(array_filter(
            array_map('strval', $variationIds),
            static fn (string $id): bool => ! isset($allowed[$id]),
        ));
    }

    /** Does this variation COUNT (CATALOG)? For a row ALREADY known to be shown, loaded with `status` and {@see self::FLAG_COLUMN}: no query. */
    public function countsOnShownPage(VariationModel $shown): bool
    {
        return $shown->status === StorefrontVisibility::VARIATION_STATUS->value && (bool) $shown->getAttribute(self::FLAG_COLUMN);
    }
}
