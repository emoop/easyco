<?php

namespace Tests\Unit\Architecture;

use Tests\TestCase;

/**
 * VAL-4a.2 (validation-architecture.md §3.2, «Can this be sold, shown, counted as available»): whether a variation may be sold, and whether it counts in a price, a sort, a size
 * list or a filter, is answered in ONE place, `App\Services\SellabilityPolicy`. Here: nobody else reads or queries the «may be sold» flag to decide. The persistence of the flag
 * (`packages/{Domain}/src/Persistence`) is not looked at. What is pinned below stores, shows or edits the flag, each with its reason. The scanner is tested on its own.
 */
class SellabilityDoorTest extends TestCase
{
    use ValueDoorSources;

    /** file => the hits it may hold, and why. */
    private const PINNED = [
        'app/Filament/Resources/ProductResource.php' => 2, // the admin product list's own yes/no filter on the stored flag
        'app/Filament/Resources/ProductResource/Pages/EditProduct.php' => 4, // the edit form's current value, and the change log of the flag (its field name)
        'app/Filament/Resources/ProductResource/Pages/EditVariableProduct.php' => 3, // the same, per variation row
        'app/Sandbox/SandboxProductPage.php' => 2, // the developer sandbox page prints the domain's own answer
        'app/Services/OrderAddLinePricer.php' => 1, // picks the refusal MESSAGE after the policy has refused
    ];

    public function test_only_the_policy_decides_on_the_may_be_sold_flag(): void
    {
        $hits = $this->doorHits(static fn (string $source): array => ValueDoorScanner::sellability($source));

        // the policy is the door; a package's persistence layer stores the flag
        $hits = array_filter(
            $hits,
            static fn (string $file): bool => $file !== 'app/Services/SellabilityPolicy.php' && ! str_contains($file, '/src/Persistence/'),
            ARRAY_FILTER_USE_KEY,
        );

        $this->assertSame(self::PINNED, $hits, 'a decision on is_purchasable outside SellabilityPolicy: ask allows() / among() / variations() / productsAndVariations()');
    }

    // ---- the scanner ----

    public function test_the_scanner_finds_each_way_around_the_door(): void
    {
        $source = <<<'PHP'
        <?php
        $a = $variation->is_purchasable;
        $b = $variation?->isPurchasable();
        $c = $variation->isEffectivelyPurchasable();
        $d = $query->where('is_purchasable', true);
        $e = $query->where('v.is_purchasable', 1);
        $f = $query->get(['id', 'is_purchasable']);
        $g = $query->where('v.'.SellabilityPolicy::FLAG_COLUMN, true);
        PHP;

        $this->assertSame([
            '->is_purchasable',
            '->isPurchasable()',
            '->isEffectivelyPurchasable()',
            'the flag as a column',
            'the flag as a column',
            'the flag as a column',
            'FLAG_COLUMN in a condition',
        ], array_column(ValueDoorScanner::sellability($source), 'what'));
    }

    public function test_the_scanner_leaves_the_allowed_forms_alone(): void
    {
        $source = <<<'PHP'
        <?php
        // ->where('is_purchasable', true) in a comment is not code
        $a = $data['is_purchasable'] ?? true;
        $b = ['is_purchasable' => true];
        $c = Toggle::make('is_purchasable')->label(__('products.fields.is_purchasable'));
        $d = $sellability->allows($id, SellabilityMode::CART);
        $model->is_purchasable = true;
        $e = $query->where('a', 1)->get(['id', SellabilityPolicy::FLAG_COLUMN]);
        $variation->setPurchasable(false);
        PHP;

        $this->assertSame([], ValueDoorScanner::sellability($source));
    }
}
