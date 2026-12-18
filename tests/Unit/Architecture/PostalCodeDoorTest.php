<?php

namespace Tests\Unit\Architecture;

use App\Services\PostalCodes;
use EasyCo\Shipping\Matching\PostcodeNormalizer;
use EasyCo\Values\PostalCode;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * VAL-3b (validation-architecture.md §3.1, «Postcode»): a postal code is read in ONE place, `App\Services\PostalCodes::parse($raw, $country)`, which builds the one `EasyCo\Values\PostalCode`
 * (the only owner of the normal forms) and asks `BgPostcodes` for Bulgaria's four digits. Everything that takes a postcode goes through the rule `ValidPostalCode` (or `DeliveryPostalCode`,
 * which is only a caller of it). Here: no postcode pattern or second normaliser written elsewhere, no `BgPostcodes::isPostcode(` outside the factory, no `new PostalCode(` /
 * `fromVerifiedParts(` outside it. What is pinned below is what is NOT validation of input, each with its reason. The scanner is tested on its own, further down.
 */
class PostalCodeDoorTest extends TestCase
{
    use ValueDoorSources;

    /** file => the hits it may hold, and why. */
    private const PINNED = [
        'app/Couriers/PickupPointLists.php' => 1, // a BG postcode is looked up in the postcode data file (reads BgPostcodes' data, not input validation)
        'app/Couriers/Settlements/SettlementBuilder.php' => 1, // the courier's postcode is matched to the BG data file
        'app/Couriers/Settlements/SettlementLinker.php' => 1, // the same: a settlement is linked through the BG data file
        'app/Services/AddressResolver.php' => 1, // the address fingerprint: ONE whitespace collapse over every field of an address (a dedupe key), not a postcode rule
        'app/Services/PostalCodes.php' => 3, // THE factory: asks BgPostcodes for Bulgaria's pattern, builds the value (PostalCode::fromVerifiedParts) in both of its branches
        'app/Support/BgPostcodes.php' => 1, // the owner of the Bulgarian pattern (^\d{4}$)
        'app/Support/OrderDeliveryGeo.php' => 1, // the region of an ORDER's BG postcode, read from the data file (an old order is never judged again)
        'packages/EasyCo/CourierBoxNow/src/BoxNowCatalogue.php' => 1, // \b(\d{4,6})\b: EXTRACTS a code from the courier's free text; it validates nothing
    ];

    /** the JS files that may hold a four-digit postcode pattern, and why: a client hint is not a second source of truth, the server decides */
    private const PINNED_JS = [
        'resources/js/storefront-place-search.js' => 'guesses the district of a BG postcode that is not in the loaded list (a suggestion order); the server rules on the postcode',
    ];

    public function test_a_postcode_is_read_and_built_only_by_the_one_factory(): void
    {
        $this->assertSame(self::PINNED, $this->doorHits(ValueDoorScanner::postalCode(...)), 'a postcode pattern, a second normaliser, BgPostcodes::isPostcode() or a PostalCode built outside PostalCodes: use PostalCodes::parse() / the ValidPostalCode rule');
    }

    public function test_the_javascript_holds_no_postcode_rule_beyond_its_pinned_hint(): void
    {
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('resources/js'), FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'js') {
                continue;
            }

            $path = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));

            foreach (preg_split('/\R/', (string) file_get_contents($file->getPathname())) ?: [] as $line) {
                if (preg_match('/\\/\^?\\\\d\{4\}\$?\\//', $line) === 1 && preg_match('/post(al)?code|zip/i', $line) === 1) {
                    $found[$path] = $path;
                }
            }
        }

        $this->assertSame(array_keys(self::PINNED_JS), array_values($found), 'a postcode pattern in a script: the server decides (PostalCodes), a hint here needs a pinned reason');
    }

    public function test_the_zone_matcher_compares_postcodes_in_the_postal_codes_own_compact_form(): void
    {
        foreach (['sw1a 1aa', " SW1A\u{00A0}1AA ", 'SW1A1AA'] as $raw) {
            $this->assertSame('SW1A1AA', PostcodeNormalizer::normalize($raw));
            $this->assertSame(PostalCode::compact($raw), PostcodeNormalizer::normalize($raw));
        }

        $this->assertSame('SW1A1AA', PostalCodes::parse('sw1a 1aa', 'GB')->key());
    }

    // ---- the scanner ----

    public function test_the_scanner_finds_each_way_around_the_door(): void
    {
        $source = <<<'PHP'
        <?php
        $a = preg_match('/^\d{4}$/', $postcode);
        $b = preg_match('/^[0-9]{4}$/', $request->postal_code);
        $c = preg_replace('/[\s\p{Z}]+/u', '', $postcode);
        $d = BgPostcodes::isPostcode($value);
        $e = new PostalCode('1000', 'BG');
        $f = PostalCode::fromVerifiedParts('1000', 'BG');
        $g = preg_match('/\b(\d{4,6})\b/', $zip);
        PHP;

        $this->assertSame([
            'a postcode pattern',
            'a postcode pattern',
            'a postcode normaliser',
            'BgPostcodes::isPostcode(',
            'new PostalCode(',
            'PostalCode::fromVerifiedParts(',
            'a postcode pattern',
        ], array_column(ValueDoorScanner::postalCode($source), 'what'));
    }

    public function test_the_scanner_leaves_the_allowed_forms_alone(): void
    {
        $source = <<<'PHP'
        <?php
        // preg_match('/^\d{4}$/', $postcode) and BgPostcodes::isPostcode($x) in a comment are not code
        $a = PostalCodes::parse($raw, 'BG');
        $b = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date);
        $c = preg_replace('/\s+/', ' ', $name);
        $d = PostalCode::compact($postcode);
        $e = $this->preg_match('/^\d{4}$/', $postcode);
        $f = new PostalCodes();
        $g = BgPostcodes::normalise($name);
        PHP;

        $this->assertSame([], ValueDoorScanner::postalCode($source));
    }
}
