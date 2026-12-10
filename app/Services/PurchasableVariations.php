<?php

namespace App\Services;

use EasyCo\Catalog\Enums\ProductStatus;
use EasyCo\Catalog\Enums\VariationStatus;
use Illuminate\Support\Facades\DB;

/**
 * THE ONE «can this line be bought now» rule (SEC-2). Every place that sells asks
 * this class, so they cannot disagree: adding to the cart and changing a quantity
 * (CartController), pricing a cart (CartPricing: the cart preview, the shipping quote
 * and checkout inside its transaction, before stock moves), and the admin order
 * editor's «add a product» (OrderAddLinePricer).
 *
 * A variation is purchasable when ALL of these hold:
 *  - the variation exists and is not soft-deleted;
 *  - it is effectively purchasable: status ACTIVE and is_purchasable (exactly
 *    Variation::isEffectivelyPurchasable());
 *  - its product exists, is not soft-deleted, and its status is ACTIVE. A DRAFT or
 *    ARCHIVED product is not on sale, whatever its variations say: Product::archive()
 *    and markAsDraft() deliberately do not cascade to the variations, so the
 *    product's own status must be read here.
 *
 * catalog_visibility is deliberately NOT part of the rule: a HIDDEN product is
 * hidden from the catalog but still sold by a direct link, POS or a phone order
 * (CatalogVisibility's own docblock; OrderLineProductSearch does not filter it).
 *
 * Price and stock are not part of it either: each has its own refusal where it is
 * checked (PriceNotConfiguredException, InsufficientStock*), unchanged.
 *
 * One read for any number of ids (purchasableAmong()); never one query per line.
 */
final class PurchasableVariations
{
    public function isPurchasable(string|int $variationId): bool
    {
        return $this->purchasableAmong([(string) $variationId]) !== [];
    }

    /**
     * The subset of $variationIds that can be bought now, as strings.
     *
     * @param  array<int, string|int>  $variationIds
     * @return array<int, string>
     */
    public function purchasableAmong(array $variationIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('strval', $variationIds),
            static fn (string $id): bool => ctype_digit($id),
        )));

        if ($ids === []) {
            return [];
        }

        return DB::table('catalog_variations')
            ->join('catalog_products', 'catalog_products.id', '=', 'catalog_variations.product_id')
            ->whereIn('catalog_variations.id', $ids)
            ->whereNull('catalog_variations.deleted_at')
            ->where('catalog_variations.status', VariationStatus::ACTIVE->value)
            ->where('catalog_variations.is_purchasable', true)
            ->whereNull('catalog_products.deleted_at')
            ->where('catalog_products.status', ProductStatus::ACTIVE->value)
            ->pluck('catalog_variations.id')
            ->map(static fn ($id): string => (string) $id)
            ->all();
    }

    /**
     * The subset of $variationIds that can NOT be bought now (unknown ids included), in the given order.
     *
     * @param  array<int, string|int>  $variationIds
     * @return array<int, string>
     */
    public function unpurchasableAmong(array $variationIds): array
    {
        $purchasable = array_flip($this->purchasableAmong($variationIds));

        return array_values(array_filter(
            array_map('strval', $variationIds),
            static fn (string $id): bool => ! isset($purchasable[$id]),
        ));
    }
}
