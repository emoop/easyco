<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * VAL-1 (VAL-0 #3): a date-time that came from a request or a form is read by App\Support\StoreDateTime::parse() and by nothing else —
 * before it, three writers read the same kind of text three ways (one of them twice converted). In app/Http and app/Services/*Writer.php
 * no `new DateTimeImmutable($…)` / `new DateTime($…)`, `Carbon::parse(` / `CarbonImmutable::parse(` / `createFromFormat(`, `strtotime(` or
 * `date_create(` may appear, EXCEPT the sites pinned below: each of them reads a value the application itself stored (a database column,
 * a timestamp it wrote), never what a merchant typed or a client sent. A new site is looked at and classified here.
 */
class StoreDateTimeParsingTest extends TestCase
{
    private const PATTERN = '/(new\s+\\\\?DateTime(?:Immutable)?\(\s*\$|\\\\?\b(?:\w+\\\\)*Carbon(?:Immutable)?::(?:parse|createFromFormat|make)\(|\bstrtotime\(|\bdate_create(?:_immutable)?\(|DateTime(?:Immutable)?::createFromFormat\()([^()]*)/';

    /** file => the parses found there, each reading a STORED value (the reason) */
    private const KNOWN_SITES = [
        // a cart's expiry the controller picks itself (a constant relative offset, no input in it)
        'app/Http/Controllers/Api/CartController.php' => ["new DateTimeImmutable(\$isAccountCart ? '+30 days' : '+10 days'"],
        // the stored expiry of an email-change token
        'app/Http/Controllers/Api/AccountEmailController.php' => ['Carbon::parse($change->expires_at'],
        // the stored creation time of a password-reset row
        'app/Http/Controllers/Api/AccountPasswordController.php' => ['Carbon::parse($row->created_at', 'Carbon::parse($row->created_at'],
        // an order's stored placed_at, and the ISO text this controller made of it
        'app/Http/Controllers/Storefront/AccountAreaController.php' => ['CarbonImmutable::parse($iso', 'CarbonImmutable::parse($order->placed_at, \'UTC\''],
        // the expiry the middleware itself stored for the guest cart cookie
        'app/Http/Middleware/PersistGuestCartToken.php' => ['Carbon::parse($expires'],
    ];

    public function test_request_and_form_dates_are_read_by_store_date_time_only(): void
    {
        $root = dirname(__DIR__, 3);
        $files = glob($root.'/app/Services/*Writer.php') ?: [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app/Http', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $file->isFile() && $file->getExtension() === 'php' && $files[] = $file->getPathname();
        }

        $this->assertGreaterThan(10, count($files), 'the scan found almost no file: the scanner is broken');

        $found = [];

        foreach ($files as $path) {
            $sites = $this->sitesIn((string) file_get_contents($path));

            if ($sites !== []) {
                sort($sites);
                $found[str_replace('\\', '/', substr($path, strlen($root) + 1))] = $sites;
            }
        }

        ksort($found);
        $known = self::KNOWN_SITES;
        ksort($known);

        $this->assertSame($known, $found, 'a date is parsed outside App\Support\StoreDateTime: a typed or sent date-time is read by StoreDateTime::parse() (no offset = the store\'s wall clock, an offset is kept). Only a value the app itself stored may be parsed directly; classify the site, then update KNOWN_SITES');
    }

    public function test_the_scanner_sees_each_kind_of_parse_and_skips_comments(): void
    {
        $sample = <<<'PHP'
            <?php
            // new DateTimeImmutable($text) in a comment does not count
            /** Carbon::parse($state) in a docblock does not count either */
            $a = new DateTimeImmutable($validated['valid_from']);
            $b = \Illuminate\Support\Carbon::parse($request->input('at'));
            $c = strtotime($text);
            $d = new DateTimeImmutable('now');
            $e = StoreDateTime::parse($text);
            PHP;

        $this->assertSame([
            "new DateTimeImmutable(\$validated['valid_from']",
            'Carbon::parse($request->input',
            'strtotime($text',
        ], $this->sitesIn($sample));
    }

    /** @return list<string> */
    private function sitesIn(string $source): array
    {
        $sites = [];

        foreach (explode("\n", $source) as $line) {
            $code = ltrim($line);

            if (str_starts_with($code, '*') || str_starts_with($code, '/*') || str_starts_with($code, '//')) {
                continue;
            }

            if (preg_match_all(self::PATTERN, $line, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    // the call without its namespace prefix, as written up to the first parenthesis inside it
                    $call = preg_replace('/^\\\\?(?:\w+\\\\)*/', '', preg_replace('/\s+/', ' ', $m[1]));
                    $sites[] = $call.$m[2];
                }
            }
        }

        return $sites;
    }
}
