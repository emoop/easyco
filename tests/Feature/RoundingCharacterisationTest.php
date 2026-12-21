<?php

namespace Tests\Feature;

use App\Services\CatalogScopeResolver;
use App\Services\CumulativeRefundShareCalculator;
use App\Services\PriceListWriter;
use App\Services\PromotionDiscountCalculator;
use App\Storefront\Badges\BadgeResolver;
use App\Storefront\ReadModels\PriceBlock;
use EasyCo\Pricing\Contracts\PriceContext;
use EasyCo\Pricing\Contracts\PriceRangeResolver;
use EasyCo\Pricing\Money;
use EasyCo\Promotions\Enums\PromotionDiscountType;
use EasyCo\Promotions\Promotion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Storefront\BuildsStorefrontCatalog;
use Tests\TestCase;

/**
 * VAL-4c, the characterisation set: every percent / split answer of the shop for a fixed set of amounts, recorded BEFORE the Rounding policy was introduced and kept after it. The only answers the owner's decisions move are the
 * «−X %» badge ones (half-up → rounded DOWN); each of those is marked «was N» below. Everything else is the same byte for byte, which is the proof that moving the maths into one place changed nothing.
 *
 * The rules, as the owner fixed them (VAL-4c, decisions 1-3):
 *  - a campaign / price-list percent is applied to ONE unit's price and the price the customer pays is rounded half-up to the minor unit; the line is unit × quantity;
 *  - a promo-code percent is applied to the SUM of the eligible lines and the DISCOUNT is rounded ONCE, half-up; the split of it across the lines keeps Money::allocate();
 *  - the badge is rounded DOWN to a whole percent;
 *  - a refund of a line, unit by unit, keeps the remainder on the last unit (the cumulative share, floor).
 */
class RoundingCharacterisationTest extends TestCase
{
    use BuildsStorefrontCatalog;
    use RefreshDatabase;

    private static int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.public.url' => 'https://cdn.test/storage']);
        $this->seedPricing();
    }

    // ---- promo code: the SUM of the eligible lines, ONE rounding ---------------------------------------------------------

    /** @return array{variationId: string, quantity: int, unitPrice: Money, lineTotal: Money} */
    private function line(string $variationId, int $quantity, int $unitMinor): array
    {
        return [
            'variationId' => $variationId,
            'quantity' => $quantity,
            'unitPrice' => Money::fromMinorUnits($unitMinor, 'EUR'),
            'lineTotal' => Money::fromMinorUnits($unitMinor * $quantity, 'EUR'),
        ];
    }

    /**
     * @param  list<array{variationId: string, quantity: int, unitPrice: Money, lineTotal: Money}>  $lines
     * @return array{int, list<int>} the discount in minor units and its split across the lines
     */
    private function promo(int $basisPoints, array $lines): array
    {
        $result = (new PromotionDiscountCalculator())->calculate(
            Promotion::create(code: 'c'.(++self::$n), discountType: PromotionDiscountType::PERCENTAGE, percentageBasisPoints: $basisPoints),
            $lines,
        );

        return [$result->amount()->minorValue(), array_map(static fn (Money $share): int => $share->minorValue(), $result->perLineShares())];
    }

    public function test_promo_50_percent_of_9_99_is_5_00(): void
    {
        $this->assertSame([500, [500]], $this->promo(5000, [$this->line('1', 1, 999)]), '499.5 → half-up 500');
    }

    public function test_promo_33_percent_of_3_times_9_99_rounds_the_sum_once(): void
    {
        $this->assertSame([989, [989]], $this->promo(3300, [$this->line('1', 3, 999)]), '29.97 × 33 % = 9.8901 → 9.89 (not 3 × 3.2967 → 3.30 each)');
    }

    public function test_promo_15_percent_of_0_01_is_nothing(): void
    {
        $this->assertSame([0, [0]], $this->promo(1500, [$this->line('1', 1, 1)]), '0.15 of a cent → 0');
    }

    public function test_promo_100_percent_is_the_whole_base(): void
    {
        $this->assertSame([2997, [2997]], $this->promo(10000, [$this->line('1', 3, 999)]));
    }

    public function test_promo_rounds_the_sum_of_two_lines_not_each_line(): void
    {
        // 10 % of (1.05 + 1.05) = 0.21 exactly; 10 % of each line alone would be 0.105 → 0.11 twice = 0.22
        $this->assertSame([21, [11, 10]], $this->promo(1000, [$this->line('1', 1, 105), $this->line('2', 1, 105)]), 'the split is Money::allocate(): the largest remainder, the first line on a tie');
    }

    public function test_promo_split_across_equal_lines_gives_the_remainder_to_the_first_line(): void
    {
        // 33 % of 0.03 = 0.0099 → 0.01; three equal weights, equal remainders: Money::allocate() hands the single cent to the FIRST line
        $this->assertSame([1, [1, 0, 0]], $this->promo(3300, [$this->line('1', 1, 1), $this->line('2', 1, 1), $this->line('3', 1, 1)]));
    }

    // ---- campaign / price list: ONE unit's price, half-up ----------------------------------------------------------------

    /** The final price of a variation in minor units, resolved the way the card resolves it. */
    private function finalMinor(int $variationId): int
    {
        $data = app(CatalogScopeResolver::class)->forVariations([(string) $variationId])[(string) $variationId];
        $quotes = app(PriceRangeResolver::class)->resolveQuotes([new PriceContext(priceableId: (string) $variationId, quantity: 1, currency: 'EUR', productId: $data['productId'], matchingScopeReferenceIds: $data['matchingScopeReferenceIds'])]);

        return $quotes[(string) $variationId]->final->gross()->minorValue();
    }

    private function campaignFinal(string $regular, string $percentage): int
    {
        $this->makeProduct(1, ['slug' => 'p', 'price' => $regular, 'stock' => 1]);

        app(PriceListWriter::class)->create([
            'name' => 'Campaign '.(++self::$n), 'percentage' => $percentage, 'is_active' => true, 'replaces_manual_sale' => false, 'confirm_all_products' => true, 'scopes' => [],
        ]);

        return $this->finalMinor(101);
    }

    public function test_campaign_50_percent_of_9_99_is_5_00(): void
    {
        $this->assertSame(500, $this->campaignFinal('9.99', '50'), 'the PRICE 4.995 → half-up 5.00 (a promo code would take the 5.00 off: 4.99 to pay)');
    }

    public function test_campaign_33_percent_of_9_99_is_6_69_a_unit_and_the_line_is_unit_times_quantity(): void
    {
        $unit = $this->campaignFinal('9.99', '33');

        $this->assertSame(669, $unit, '6.6933 → 6.69');
        $this->assertSame(2007, Money::fromMinorUnits($unit, 'EUR')->multiply(3)->minorValue(), '3 × 6.69, never round(3 × 6.6933)');
    }

    public function test_campaign_15_percent_of_0_01_stays_0_01(): void
    {
        $this->assertSame(1, $this->campaignFinal('0.01', '15'), '0.0085 → 0.01');
    }

    public function test_price_list_99_99_percent_of_9_99_rounds_to_0_00(): void
    {
        $this->assertSame(0, $this->campaignFinal('9.99', '99.99'), '0.000999 → 0.00: the ceiling 99.99 % keeps a price above zero only while the regular price is 50.00 or more');
    }

    public function test_price_list_99_99_percent_of_100_00_is_0_01(): void
    {
        $this->assertSame(1, $this->campaignFinal('100.00', '99.99'));
    }

    // ---- the «−X %» badge ------------------------------------------------------------------------------------------------

    /** @return array<string, array{int, int, int}> regular, final, the whole percent */
    public static function badges(): array
    {
        return [
            '12.5 % off (10.00 → 8.75): was −13, now rounded down' => [1000, 875, 12],
            '66.5 % off (10.00 → 3.35): was −67, now rounded down' => [1000, 335, 66],
            '0.5 % off (100.00 → 99.50): was −1, now 0 (no percent badge)' => [10000, 9950, 0],
            '33.3 % off (10.00 → 6.67)' => [1000, 667, 33],
            '50 % off exactly' => [1000, 500, 50],
            '10 % off exactly' => [999, 899, 10],
            'not discounted' => [1000, 1000, 0],
        ];
    }

    #[DataProvider('badges')]
    public function test_the_badge_percent(int $regular, int $final, int $expected): void
    {
        $this->assertSame($expected, BadgeResolver::percent(new PriceBlock($final, $final, 'EUR', $regular)));
    }

    // ---- refund of a line, unit by unit ----------------------------------------------------------------------------------

    public function test_a_line_of_10_00_times_3_refunds_3_33_3_33_3_34(): void
    {
        $calculator = new CumulativeRefundShareCalculator();
        $paid = Money::fromMinorUnits(1000, 'EUR');
        $shares = [
            $calculator->shareFor($paid, 3, 0, 1)->minorValue(),
            $calculator->shareFor($paid, 3, 1, 1)->minorValue(),
            $calculator->shareFor($paid, 3, 2, 1)->minorValue(),
        ];

        $this->assertSame([333, 333, 334], $shares);
        $this->assertSame(1000, array_sum($shares));
        $this->assertSame(666, $calculator->shareFor($paid, 3, 0, 2)->minorValue(), 'two units at once = the two single shares added');
        $this->assertSame(667, $calculator->shareFor($paid, 3, 1, 2)->minorValue(), 'the last two units carry the remainder');
    }

    public function test_a_line_of_0_01_times_3_puts_the_whole_cent_on_the_last_unit(): void
    {
        $calculator = new CumulativeRefundShareCalculator();
        $paid = Money::fromMinorUnits(1, 'EUR');

        $this->assertSame([0, 0, 1], [
            $calculator->shareFor($paid, 3, 0, 1)->minorValue(),
            $calculator->shareFor($paid, 3, 1, 1)->minorValue(),
            $calculator->shareFor($paid, 3, 2, 1)->minorValue(),
        ]);
    }
}
