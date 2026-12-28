<?php

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * VAL-4f (validation-architecture.md §3.1, «Now»): there is ONE source of «now». In `app/`, `routes/` and `config/` it is Laravel's `now()` / `Carbon::now()` / `Date::now()`, which honour `Carbon::setTestNow()`, and
 * `->toDateTimeImmutable()` where a DateTimeImmutable is wanted. In the pure-PHP part of a package (everything but `Persistence/` and `Providers/`, which are the Laravel side) NO «now» is read at all: the time is a parameter
 * (`occurredAt`, `placedAt`, `recordedAt` …), or, where a package truly needs a clock, `Psr\Clock\ClockInterface` bound in the app to a Carbon-backed clock.
 *
 * What reads the clock outside the door: `new DateTimeImmutable()` / `new DateTime()` / `new Carbon()` with no argument, with `null`, with `'now'` or with a relative text (`'+30 days'`, `'today'`); `time()`, `microtime(`,
 * `hrtime(`, `date()` / `gmdate()` / `strtotime()` with no timestamp, `getdate()`, `mktime()` with no argument, `date_create()` without a date; `Carbon::parse('now')`; and `createFromFormat()` with a format that has neither
 * `!` nor `|` (the fields it does not name take the current time). What is pinned below is not a business decision (a duration for a log, a file's age, a name with a stamp), each with its reason, so the list can only shrink.
 * The scanner is tested on its own.
 */
class ClockDoorTest extends TestCase
{
    /** file => the sites it may hold, and why. */
    private const PINNED = [
        // a duration for a log line (hrtime is a monotonic timer, not a date)
        'app/Couriers/AllowlistedCourierHttp.php' => 2,
        'app/Services/CarrierCallGuard.php' => 3,
        // a budget in seconds for one DNS check (microtime as a stopwatch)
        'app/Mail/Dns/DnsChecker.php' => 2,
        // a cache-buster in a preview URL, never compared with anything
        'app/Filament/Design/Zones/ProductPageZone.php' => 1,
        // `new DateTimeImmutable()` as the default of Product::$createdAt. Product.php is FROZEN (CLAUDE.md, «Do not touch without explicit instruction»): the fix (a `createdAt` parameter of createSimple()/createVariable(), or a ClockInterface) waits for the owner's word
        'packages/EasyCo/Catalog/src/Product.php' => 1,
        // `createFromFormat('Y-m-d H:i:s', $month.'-01 00:00:00')`: the format names all six fields and the text gives all six, so nothing is taken from the clock (a month filter of the media list)
        'app/Media/MediaFilters.php' => 1,
        // the age of a temporary preview file is compared with the file's own modification time (the file system's clock), not with a stored instant
        'app/Http/Controllers/Storefront/CookiePreviewController.php' => 1,
        'app/Http/Controllers/Storefront/DesignPreviewController.php' => 1,
        'app/Http/Controllers/Storefront/FooterPreviewController.php' => 1,
        'app/Http/Controllers/Storefront/HeaderPreviewController.php' => 1,
    ];

    public function test_nothing_reads_the_clock_outside_the_door(): void
    {
        $found = [];

        foreach ($this->sources() as $path => $source) {
            $hits = self::scan($source, self::isPure($path, $source));

            if ($hits !== []) {
                $found[$path] = count($hits);
            }
        }

        ksort($found);
        $pinned = self::PINNED;
        ksort($pinned);

        $this->assertSame($pinned, $found, 'a «now» read outside the door: use now() / Carbon::now() / Date::now() (->toDateTimeImmutable() for a DateTimeImmutable) in app/, a parameter or Psr\Clock\ClockInterface in a package. Only a duration, a file age or a name stamp is pinned here, with its reason');
    }

    // ---- the scanner ----

    public function test_the_scanner_finds_each_way_to_read_the_clock(): void
    {
        $source = <<<'PHP'
        <?php
        $a = new DateTimeImmutable();
        $b = new \DateTime('now');
        $c = new DateTimeImmutable('NOW', $zone);
        $d = new \Carbon\CarbonImmutable(null);
        $e = new DateTimeImmutable('+30 days');
        $f = new DateTimeImmutable($isAccount ? '+30 days' : '+10 days');
        $g = new DateTimeImmutable('tomorrow');
        $h = time();
        $i = microtime(true);
        $j = hrtime(true);
        $k = date('Y-m-d');
        $l = strtotime('+1 week');
        $m = \Illuminate\Support\Carbon::parse('now');
        $n = DateTimeImmutable::createFromFormat('Y-m-d', $text);
        $o = gmdate('c');
        $p = date_create();
        PHP;

        $this->assertSame([
            'new DateTimeImmutable() with no date',
            "new DateTime('now')",
            "new DateTimeImmutable('NOW')",
            'new CarbonImmutable(null)',
            "new DateTimeImmutable('+30 days')",
            "new DateTimeImmutable('+30 days')",
            "new DateTimeImmutable('tomorrow')",
            'time()',
            'microtime(',
            'hrtime(',
            'date() with no timestamp',
            'strtotime() with no base',
            "Carbon::parse('now')",
            'createFromFormat() without ! or |',
            'gmdate() with no timestamp',
            'date_create() with no date',
        ], array_column(self::scan($source, false), 'what'));
    }

    public function test_the_scanner_passes_the_door_and_the_forms_that_read_no_clock(): void
    {
        $source = <<<'PHP'
        <?php
        // new DateTimeImmutable() in a comment is not code
        /** time() in a docblock is not code */
        $a = now()->toDateTimeImmutable();
        $b = \Carbon\Carbon::now();
        $c = Date::now()->subDays(3);
        $d = new DateTimeImmutable($text);
        $e = new DateTimeImmutable('2027-01-15 10:00:00', new DateTimeZone('UTC'));
        $f = new DateTimeImmutable('@'.$stamp);
        $g = date('Y-m-d', $timestamp);
        $h = strtotime($text, $base);
        $i = DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        $j = DateTimeImmutable::createFromFormat('Y-m-d|', $day);
        $k = $at->modify('+30 days');
        $l = $this->time();
        $m = Carbon::parse($row->created_at);
        $n = new DateTimeZone('now');
        $o = $clock->now();
        PHP;

        $this->assertSame([], self::scan($source, false));
    }

    public function test_a_package_s_pure_side_may_not_even_use_the_laravel_door(): void
    {
        $source = <<<'PHP'
        <?php
        $a = now();
        $b = \Illuminate\Support\Carbon::now()->getTimestamp();
        $c = Carbon::today();
        $d = Date::now();
        $e = $clock->now();
        $f = $this->now();
        PHP;

        $this->assertSame(['now()', 'Carbon::now()', 'Carbon::today()', 'Date::now()'], array_column(self::scan($source, true), 'what'));
        $this->assertSame([], self::scan($source, false));
    }

    public function test_which_files_are_the_pure_side_of_a_package(): void
    {
        $plain = "<?php\nclass A {}";

        $this->assertTrue(self::isPure('packages/EasyCo/Order/src/Order.php', $plain));
        $this->assertFalse(self::isPure('packages/EasyCo/Account/src/Security/SignedLink.php', "<?php\n\\Illuminate\\Support\\Carbon::now();"), 'a file that names Laravel is the Laravel side');
        $this->assertFalse(self::isPure('packages/EasyCo/Order/src/Persistence/Eloquent/EloquentOrderRepository.php', $plain));
        $this->assertFalse(self::isPure('packages/EasyCo/Order/src/Providers/OrderServiceProvider.php', $plain));
        $this->assertFalse(self::isPure('app/Services/CheckoutOrchestrator.php', $plain));
    }

    /**
     * @return list<array{line: int, what: string}>
     */
    private static function scan(string $source, bool $pure): array
    {
        $t = [];

        foreach (token_get_all($source) as $token) {
            if (! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG], true)) {
                $t[] = $token;
            }
        }

        $text = static fn (int $i): string => is_array($t[$i] ?? null) ? $t[$i][1] : (string) ($t[$i] ?? '');
        $line = static fn (int $i): int => is_array($t[$i] ?? null) ? $t[$i][2] : 0;
        $hits = [];
        $last = static fn (string $name): string => (string) preg_replace('/^.*\\\\/', '', $name);
        $relative = '/^\s*(now|today|tomorrow|yesterday|midnight|noon|[+-]\s*\d|next\b|last\b|first\b|this\b)/i';

        foreach ($t as $i => $token) {
            if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }

            $name = $last($token[1]);
            $before = $text($i - 1);

            // new DateTime… ( … )
            if ($before === 'new' && in_array($name, ['DateTime', 'DateTimeImmutable', 'Carbon', 'CarbonImmutable'], true) && $text($i + 1) === '(') {
                $first = self::firstArgument($t, $i + 1);
                $literals = array_filter($first, static fn ($x): bool => is_array($x) && $x[0] === T_CONSTANT_ENCAPSED_STRING);
                $relativeLiteral = null;

                foreach ($literals as $literal) {
                    if (preg_match($relative, trim($literal[1], '\'"')) === 1) {
                        $relativeLiteral = trim($literal[1], '\'"');

                        break;
                    }
                }

                if ($first === []) {
                    $hits[] = ['line' => $line($i), 'what' => "new $name() with no date"];
                } elseif (count($first) === 1 && strtolower($text(array_key_first($first))) === 'null') {
                    $hits[] = ['line' => $line($i), 'what' => "new $name(null)"];
                } elseif ($relativeLiteral !== null) {
                    $hits[] = ['line' => $line($i), 'what' => "new $name('$relativeLiteral')"];
                }

                continue;
            }

            // a plain function call
            if ($text($i + 1) === '(' && ! in_array($before, ['->', '?->', '::', 'function', 'new'], true)) {
                $count = count(self::arguments($t, $i + 1));
                $what = match (strtolower($name)) {
                    'time' => 'time()',
                    'microtime' => 'microtime(',
                    'hrtime' => 'hrtime(',
                    'getdate', 'localtime' => $count === 0 ? strtolower($name).'() with no timestamp' : null,
                    'date', 'gmdate', 'idate' => $count === 1 ? strtolower($name).'() with no timestamp' : null,
                    'strtotime' => $count === 1 ? 'strtotime() with no base' : null,
                    'mktime', 'gmmktime' => $count === 0 ? strtolower($name).'() with no arguments' : null,
                    'date_create', 'date_create_immutable' => $count === 0 ? strtolower($name).'() with no date' : null,
                    default => null,
                };

                if (strtolower($name) === 'time' && $count > 0) {
                    $what = null;
                }

                if ($what !== null) {
                    $hits[] = ['line' => $line($i), 'what' => $what];
                }

                // the Laravel door, in the pure side of a package
                if ($pure && in_array(strtolower($name), ['now', 'today'], true)) {
                    $hits[] = ['line' => $line($i), 'what' => strtolower($name).'()'];
                }

                continue;
            }

            // Carbon::… / DateTimeImmutable::… / Date::…
            if ($text($i + 1) === '::' && in_array($name, ['Carbon', 'CarbonImmutable', 'DateTime', 'DateTimeImmutable', 'Date'], true) && $text($i + 3) === '(') {
                $method = strtolower($text($i + 2));
                $arguments = self::arguments($t, $i + 3);

                if (in_array($method, ['parse', 'make', 'create'], true)) {
                    $first = $arguments[0] ?? [];
                    $literal = null;

                    foreach ($first as $x) {
                        if (is_array($x) && $x[0] === T_CONSTANT_ENCAPSED_STRING && preg_match($relative, trim($x[1], '\'"')) === 1) {
                            $literal = trim($x[1], '\'"');
                        }
                    }

                    if ($literal !== null) {
                        $hits[] = ['line' => $line($i), 'what' => "Carbon::{$method}('$literal')"];
                    }
                }

                if ($method === 'createfromformat') {
                    $format = isset($arguments[0]) ? reset($arguments[0]) : null;

                    if (is_array($format) && $format[0] === T_CONSTANT_ENCAPSED_STRING && ! str_contains($format[1], '!') && ! str_contains($format[1], '|')) {
                        $hits[] = ['line' => $line($i), 'what' => 'createFromFormat() without ! or |'];
                    }
                }

                if ($pure && in_array($method, ['now', 'today', 'tomorrow', 'yesterday'], true)) {
                    $hits[] = ['line' => $line($i), 'what' => "$name::$method()"];
                }
            }
        }

        return $hits;
    }

    /** @return list<mixed> the tokens of the first argument of the call whose `(` is at $open */
    private static function firstArgument(array $t, int $open): array
    {
        return self::arguments($t, $open)[0] ?? [];
    }

    /** @return list<list<mixed>> the tokens of each top-level argument of the call whose `(` is at $open */
    private static function arguments(array $t, int $open): array
    {
        $arguments = [];
        $current = [];
        $depth = 0;

        for ($i = $open; $i < count($t); $i++) {
            $x = $t[$i];
            $s = is_array($x) ? $x[1] : $x;

            if (in_array($s, ['(', '[', '{'], true)) {
                $depth++;

                if ($depth === 1) {
                    continue;
                }
            } elseif (in_array($s, [')', ']', '}'], true)) {
                $depth--;

                if ($depth === 0) {
                    break;
                }
            }

            if ($depth === 1 && $s === ',') {
                $arguments[] = $current;
                $current = [];

                continue;
            }

            $current[$i] = $x;
        }

        if ($current !== []) {
            $arguments[] = $current;
        }

        return $arguments;
    }

    /**
     * The pure-PHP side of a package: a file of its `src/` that is not the Laravel side — not under `Persistence/` or `Providers/`, and naming no `Illuminate\` class (an adapter such as the media storage or the signed link is Laravel
     * code and may use the Laravel door).
     */
    private static function isPure(string $path, string $source): bool
    {
        return preg_match('#^packages/EasyCo/[^/]+/src/#', $path) === 1
            && preg_match('#/src/(?:.+/)?(?:Persistence|Providers)/#', $path) !== 1
            && ! str_contains($source, 'Illuminate\\');
    }

    /** @return array<string, string> relative path => source */
    private function sources(): array
    {
        $sources = [];
        $roots = [base_path('app'), base_path('routes'), base_path('config'), ...glob(base_path('packages/EasyCo/*/src'))];

        foreach ($roots as $root) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php') {
                    $sources[str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1))] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        $this->assertGreaterThan(500, count($sources), 'the scan found almost no file: the scanner is broken');

        return $sources;
    }
}
