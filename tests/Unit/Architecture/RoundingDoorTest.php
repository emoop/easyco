<?php

namespace Tests\Unit\Architecture;

use Tests\TestCase;

/**
 * VAL-4c (validation-architecture.md §3.1, «Percent»): percent-of-money maths and its rounding happen in ONE place, `EasyCo\Pricing\Rounding` (with `BasisPoints`, the one percent). A campaign or price-list price after a
 * percent, a promo-code discount, a refund share and the «−X %» of a badge all call a named rule of it; nobody writes `intdiv()`, `round()`, `floor()`, `ceil()`, `* 10000` or `* 100` on a discount, and nobody keeps a
 * `roundedDivide()` of their own. What is pinned below is not percent-of-money, with the reason. The scanner is tested on its own.
 */
class RoundingDoorTest extends TestCase
{
    use ValueDoorSources;

    /** The door itself: it is what the rule protects. */
    private const THE_DOOR = 'packages/EasyCo/Pricing/src/Rounding.php';

    /** file => the hits it may hold, and why. */
    private const PINNED = [
        'app/Couriers/PickupPointSyncer.php' => 1, // a share of a COUNT of rows (the shrink guard of a courier's list), not money
        'app/Couriers/Settlements/SettlementSyncer.php' => 1, // the same guard on a count of settlements
        'app/Filament/Resources/ShippingMethodResource.php' => 1, // 10000 is a picker's option limit
        'app/Services/OrderAdminReader.php' => 1, // a stored line's unit price for display, shown only when the amount divides by the quantity exactly: nothing is rounded
        'app/Storefront/Appearance/AppearanceCompiler.php' => 1, // a colour channel, not money
        'packages/EasyCo/CourierBoxNow/src/BoxNowDeliveryRequest.php' => 1, // a cash-on-delivery amount split over the parcels of one shipment, the whole amount kept: not a percent
        'packages/EasyCo/CourierBoxNow/src/BoxNowMoney.php' => 1, // minor units written as the decimal text the courier's API takes
        'packages/EasyCo/Pricing/src/Money.php' => 1, // Money::allocate(): an amount split by weights, the whole amount kept (the split of a promo discount across lines)
        'packages/EasyCo/Pricing/src/Price.php' => 1, // taxRatePercent(): a display figure, "never used internally for calculations"; the tax itself goes through Rounding::halfUp()
    ];

    public function test_percent_of_money_is_computed_and_rounded_only_by_the_one_policy(): void
    {
        $found = $this->doorHits(ValueDoorScanner::rounding(...));
        unset($found[self::THE_DOOR]);

        $this->assertSame(self::PINNED, $found, 'percent maths or a rounding on money outside EasyCo\Pricing\Rounding: call Rounding::percentOf() / afterPercentOff() / wholePercentOff() / cumulativeShare() / halfUp()');
    }

    public function test_the_policy_and_the_percent_are_the_ones_the_callers_use(): void
    {
        $calls = [
            'app/Services/PromotionDiscountCalculator.php' => 'Rounding::percentOf(',
            'packages/EasyCo/Pricing/src/Persistence/Eloquent/PriceListResolutionEngine.php' => 'Rounding::afterPercentOff(',
            'app/Storefront/Badges/BadgeResolver.php' => 'Rounding::wholePercentOff(',
            'app/Services/CumulativeRefundShareCalculator.php' => 'Rounding::cumulativeShare(',
            'packages/EasyCo/Pricing/src/Price.php' => 'Rounding::halfUp(',
        ];

        foreach ($calls as $file => $call) {
            $this->assertStringContainsString($call, (string) file_get_contents(base_path($file)), "$file must call $call");
        }
    }

    // ---- the scanner ----

    public function test_the_scanner_finds_each_way_around_the_door(): void
    {
        $source = <<<'PHP'
        <?php
        $a = intdiv($base->minorValue() * $basisPoints, 10000);
        $b = (int) round($price * (100 - $percent) / 100);
        $c = floor($discount);
        $d = ceil($amountMinor / 3);
        $e = bcdiv($amount, '3', 2);
        $f = $minor * $rate / 10000;
        $g = $priceMinor * $percent / 100;
        $h = $amountMinor / 100 * $share;
        function roundedDivide(int $n, int $d): int {}
        function halfUp(int $n, int $d): int {}
        PHP;

        $this->assertSame([
            'intdiv( on money or a percent',
            '10000, the basis-points denominator',
            'round( on money or a percent',
            '* 100 or / 100 on money or a percent',
            'floor( on money or a percent',
            'ceil( on money or a percent',
            'bcdiv( on money or a percent',
            '10000, the basis-points denominator',
            '* 100 or / 100 on money or a percent',
            '* 100 or / 100 on money or a percent',
            'a rounding helper of its own (roundedDivide)',
            'a rounding helper of its own (halfUp)',
        ], array_column(ValueDoorScanner::rounding($source), 'what'));
    }

    public function test_the_scanner_leaves_the_allowed_forms_alone(): void
    {
        $source = <<<'PHP'
        <?php
        // intdiv($amount, 10000) in a comment is not code
        $a = Rounding::percentOf($base, BasisPoints::of(1000));
        $b = Rounding::afterPercentOff($unit, $off);
        $c = Rounding::wholePercentOff($regular, $final);
        $d = $rate > BasisPoints::MAX;
        $e = intdiv($pageSize, 2);
        $f = (int) round($width * $ratio);
        $g = $items->perPage(100);
        $h = $count * 100 / $total;
        $i = $row->price->halfUp();
        PHP;

        $this->assertSame([], ValueDoorScanner::rounding($source));
    }
}
