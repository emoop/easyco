<?php

namespace Tests\Unit\Architecture;

use App\Services\Quantities;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * VAL-4a (validation-architecture.md §3.1, «Quantity»): a quantity somebody asked for is read in ONE place, `App\Services\Quantities::parse($raw, $max)`, which builds the one
 * `EasyCo\Values\Quantity` and holds the one cart line cap. Here: no `(int)` cast or `intval()` of a quantity, no rule list on a quantity, no `max:99` or second 99, no `Quantity`
 * built elsewhere. What is pinned below is not a requested sale quantity, or is read after the form refused what is not one, each with its reason. The scanner is tested on its own.
 */
class QuantityDoorTest extends TestCase
{
    use ValueDoorSources;

    /** file => the hits it may hold, and why. */
    private const PINNED = [
        'app/Filament/Pages/ShippingOverview.php' => 2, // the shipping calculator's imaginary parcel, with its own limit: nothing is sold or stored
        'app/Filament/Resources/OrderResource.php' => 8, // 1: a RETURNED quantity (0 = none, at most what remains, may exceed the cart cap); 7: the edit rows' own show / hide logic, on values their field rules bound to 0 … current
        'app/Http/Controllers/Api/StockLevelController.php' => 4, // a STOCK level (0 … the column's width), the StockAdjuster's own door
        'app/Services/CatalogDeletion.php' => 1, // a stock figure read from the database
        'app/Services/Quantities.php' => 2, // THE factory: the cap, and Quantity::fromVerifiedParts
        'app/Services/RefundOperationFingerprint.php' => 1, // a fingerprint of a return that was already validated
        'packages/EasyCo/OperationalSales/src/Persistence/Eloquent/EloquentSaleLineRepository.php' => 2, // SUMs of stored quantities
    ];

    public function test_a_quantity_is_read_and_limited_only_by_the_one_factory(): void
    {
        $this->assertSame(self::PINNED, $this->doorHits(ValueDoorScanner::quantity(...)), 'a quantity read, limited or built outside Quantities: use Quantities::parse() / the ValidQuantity rule / Quantities::CART_LINE_MAX');
    }

    public function test_the_storefront_script_holds_the_same_cap_and_never_cuts_a_value_into_a_quantity(): void
    {
        $caps = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('resources/js'), FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'js') {
                continue;
            }

            $script = (string) file_get_contents($file->getPathname());
            preg_match_all('/MAX_QUANTITY\s*=\s*(\d+)/', $script, $found);
            $caps = array_merge($caps, array_map('intval', $found[1]));

            $this->assertDoesNotMatchRegularExpression('/(parseInt|parseFloat|Number)\((String\()?(qtyInput|input)\.value/', $script, $file->getFilename().': read a quantity box with wholeQuantity()');
            $this->assertDoesNotMatchRegularExpression('/(qtyInput|input)\.value\.replace\(\/\\\\D/', $script, $file->getFilename().': stripping what is not a digit turns «1.5» into 15');
        }

        $this->assertSame([Quantities::CART_LINE_MAX], $caps, 'the script holds ONE copy of the server cap');
    }

    // ---- the scanner ----

    public function test_the_scanner_finds_each_way_around_the_door(): void
    {
        $source = <<<'PHP'
        <?php
        $a = (int) $request->input('quantity');
        $b = intval($data['qty'] ?? 0);
        $c = (int) $quantity;
        $d = ['quantity' => 'required|integer|min:1'];
        $e = ['quantity' => ['required', 'integer']];
        $f = ['lines' => 'max:99'];
        $maxQuantity = min(99, $stock);
        $g = new Quantity(3);
        $h = Quantity::fromVerifiedParts(3);
        PHP;

        $this->assertSame([
            'an integer cast of a quantity',
            'an integer cast of a quantity',
            'an integer cast of a quantity',
            'a quantity rule list',
            'a quantity rule list',
            'max:99',
            'the cap written as a number',
            'new Quantity(',
            'Quantity::fromVerifiedParts(',
        ], array_column(ValueDoorScanner::quantity($source), 'what'));
    }

    public function test_the_scanner_leaves_the_allowed_forms_alone(): void
    {
        $source = <<<'PHP'
        <?php
        // (int) $request->input('quantity') in a comment is not code
        $a = Quantities::parse($request->input('quantity'));
        $b = (int) $level->quantity;
        $c = (int) $data['stock_quantity'];
        $d = ['quantity' => 'integer'];
        $e = ['quantity' => $this->quantityRules()];
        $f = ['priority' => 'max:999'];
        $g = $priority > 99;
        $h = min(Quantities::CART_LINE_MAX, $stock);
        $i = (int) $row->id + $quantity;
        PHP;

        $this->assertSame([], ValueDoorScanner::quantity($source));
    }
}
