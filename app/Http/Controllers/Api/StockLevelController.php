<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StockAdjuster;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read + set (absolute, or compare-and-swap with `expected_quantity`,
 * VAL-1) only — no increase()/decrease() HTTP surface, by deliberate
 * scope decision. Every write goes through App\Services\StockAdjuster.
 * See inventory-domain-design.md §9.
 */
class StockLevelController extends Controller
{
    public function __construct(
        private readonly StockLevelRepository $stockLevels,
        private readonly StockAdjuster $stock,
    ) {
    }

    public function show(Request $request, string $variationId): JsonResponse
    {
        $request->merge(['variation_id' => $variationId]);
        $request->validate([
            'variation_id' => 'required|exists:catalog_variations,id',
        ]);

        // findByVariationId() never returns null — a variation with no
        // row yet is quantity=0, not a 404 (inventory-domain-design.md §5).
        $stockLevel = $this->stockLevels->findByVariationId($variationId);

        return response()->json([
            'variation_id' => $stockLevel->variationId(),
            'quantity' => $stockLevel->quantity(),
        ]);
    }

    /**
     * VAL-1: the absolute set stays (an external system may be the source of truth for the stock). With `expected_quantity` the write
     * is a compare-and-swap (StockAdjuster::setIfUnchanged()): when the stock is no longer that number — a checkout sold meanwhile —
     * nothing is written and the answer is 409 with the current quantity, so the caller can decide again. See
     * inventory-domain-design.md §9.
     */
    public function update(Request $request, string $variationId): JsonResponse
    {
        $request->merge(['variation_id' => $variationId]);
        $validated = $request->validate([
            'variation_id' => 'required|exists:catalog_variations,id',
            // The ceiling is stock_levels.quantity's own column width
            // (unsignedInteger) — the widest value the column can hold is a
            // legitimate value, and anything above it is a 422 field error
            // rather than a 500 from MySQL. A narrower business cap is a
            // later decision, not this one.
            'quantity' => 'required|integer|min:0|max:'.StockAdjuster::MAX_QUANTITY,
            'expected_quantity' => 'sometimes|integer|min:0|max:'.StockAdjuster::MAX_QUANTITY,
        ]);

        $quantity = (int) $validated['quantity'];

        if (array_key_exists('expected_quantity', $validated)) {
            $swap = $this->stock->setIfUnchanged($variationId, (int) $validated['expected_quantity'], $quantity);

            if (! $swap->swapped) {
                return response()->json([
                    'message' => __('api.stock.changed'),
                    'variation_id' => $variationId,
                    'current_quantity' => $swap->current,
                ], 409);
            }
        } else {
            $this->stock->set($variationId, $quantity);
        }

        return response()->json([
            'variation_id' => $variationId,
            'quantity' => $this->stockLevels->findByVariationId($variationId)->quantity(),
        ]);
    }
}
