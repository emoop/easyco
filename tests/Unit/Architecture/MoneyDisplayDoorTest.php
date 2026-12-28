<?php

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * VAL-4e (validation-architecture.md §3.1, «Money shown as text»): an amount becomes TEXT in one place, `App\Services\PriceDisplayFormatter` (the storefront reaches it through `App\Storefront\Support\PriceFormatter`), on top of
 * `Money::decimalValue()` — the currency's own decimal places, never two assumed. Nobody turns minor units into text by hand: no `number_format(`, `/ 100`, `* 100`, `intdiv(…, 100)`, `% 100`, `sprintf('%.2f')` or `toFixed(` on a money
 * value, and no `decimalValue() . ' ' . code` of one's own, in `app/`, the `src` of every package, the Blade views and `resources/js` (a script gets the already-formatted text from the server, or the decimals the server sends). A JPY 1500 written
 * `/ 100` read «15.00»; a KWD amount lost its third decimal.
 *
 * What is pinned below is not money TEXT, with the reason. Money INPUT (`MoneyInput`) and the percent maths (`RoundingDoorTest`) are other doors. The scanner is tested on its own.
 */
class MoneyDisplayDoorTest extends TestCase
{
    /** The doors themselves: what the rule protects. */
    private const DOORS = [
        'app/Services/PriceDisplayFormatter.php',
        'app/Storefront/Support/PriceFormatter.php',
        'packages/EasyCo/Pricing/src/Money.php',
    ];

    /** file => the hits it may hold, and why. */
    private const PINNED = [
        // A COURIER wire format, not display: BoxNow's API takes the amount as a decimal string with two places, whatever the shop shows (BoxNowMoney's own docblock).
        'packages/EasyCo/CourierBoxNow/src/BoxNowMoney.php' => 1,
        // A refusal text built INSIDE the Pricing package, which cannot reach the app's formatter (a domain package never depends on app/): its digits are Money::decimalValue() (the currency's own places) and the ISO code, the very form withCode() writes.
        'packages/EasyCo/Pricing/src/RestrictedPriceWriteGuard.php' => 2,
        // `100 * (regular - final) / regular` is a whole PERCENT, the policy's own maths (RoundingDoorTest's door), not a money text.
        'packages/EasyCo/Pricing/src/Rounding.php' => 1,
    ];

    /** The money words a line (and the line before and after it) must hold for a form below to count. */
    private const MONEY = '/minor|money|amount|price|cost|discount|refund|currency|\bcod\b|decimalValue/i';

    public function test_money_becomes_text_only_in_the_one_formatter(): void
    {
        $found = [];

        foreach ($this->sources() as $path => [$kind, $source]) {
            if (in_array($path, self::DOORS, true)) {
                continue;
            }

            $hits = self::scan($source, $kind);

            if ($hits !== []) {
                $found[$path] = count($hits);
            }
        }

        ksort($found);

        $this->assertSame(self::PINNED, $found, 'money written as text by hand (number_format / "/ 100" / "* 100" / sprintf %.Nf / toFixed / decimalValue() . " " . code): use PriceDisplayFormatter (format() with the shop\'s symbol, withCode() with the ISO code) — or, in a script, the text the server sends');
    }

    public function test_the_callers_use_the_door(): void
    {
        $calls = [
            'resources/views/filament/orders/voucher-block.blade.php' => 'withCode(',
            'app/Storefront/Support/PriceFormatter.php' => 'PriceDisplayFormatter',
            'resources/views/sandbox/partials/api.blade.php' => 'Currency::decimalPlacesByCode()',
            'app/Filament/Resources/OrderResource/RefundDialog.php' => 'withCode(',
            'app/Filament/Resources/OrderResource/PaymentReceiptDialog.php' => 'withCode(',
        ];

        foreach ($calls as $file => $call) {
            $this->assertStringContainsString($call, (string) file_get_contents(base_path($file)), "$file must use $call");
        }
    }

    // ---- the scanner ----

    public function test_the_scanner_finds_each_hand_made_money_text(): void
    {
        $php = <<<'PHP'
        <?php
        $a = number_format($order->total_minor / 100, 2, '.', ' ');
        $b = $priceMinor * 100;
        $c = intdiv($amountMinor, 100).'.'.str_pad((string) ($amountMinor % 100), 2, '0');
        $d = sprintf('%.2f', $money);
        $e = $amount->decimalValue().' '.$amount->currency()->code();
        $f = number_format(
            $discountMinor,
            2
        );
        PHP;

        $this->assertSame([
            'number_format( on money',
            '/ 100 or * 100 on money',
            'intdiv( by 100 or % 100 on money',
            'a float format (%.Nf / toFixed) on money',
            'decimalValue() . " " . code on money',
            'number_format( on money',
        ], array_column(self::scan($php, 'php'), 'what'));

        $blade = "{{-- a comment --}}\n<span>{{ number_format(\$line->amount_minor / 100, 2) }} {{ \$currency }}</span>\n";
        $this->assertSame(['number_format( on money'], array_column(self::scan($blade, 'blade'), 'what'));

        $js = "var text = (amount.minor / 100).toFixed(2) + ' ' + amount.currency;\nvar n = price.toLocaleString('bg');\n";
        $this->assertSame(['/ 100 or * 100 on money', 'a float format (%.Nf / toFixed) on money'], array_column(self::scan($js, 'js'), 'what'), 'toLocaleString is a number format of its own');
    }

    public function test_the_scanner_leaves_the_allowed_forms_alone(): void
    {
        $php = <<<'PHP'
        <?php
        // number_format($amountMinor / 100) in a comment is not code
        /** $priceMinor * 100 in a docblock is not code */
        $a = number_format($bytes / 1048576, 2).' MB';
        $b = number_format($ratio, 2);
        $c = $count * 100 / $total;
        $g = 'calc(100vw - 4rem)';
        $i = $page * 25;
        $d = app(PriceDisplayFormatter::class)->format($money->decimalValue(), $money->currency());
        $e = app(PriceDisplayFormatter::class)->withCode($money);
        $f = $amountMinor / 1000;
        $h = $money->minorValue();
        PHP;

        $this->assertSame([], self::scan($php, 'php'));

        $blade = "{{-- {{ number_format(\$amountMinor / 100) }} --}}\n<p>{{ \$prices->format(\$price->fromMinor, \$price->currency) }}</p>\n";
        $this->assertSame([], self::scan($blade, 'blade'));

        $js = "// (amount.minor / 100).toFixed(2)\nvar n = (bytes / 1024).toFixed(1) + ' KB';\nreturn template.replace(zero, text);\n";
        $this->assertSame([], self::scan($js, 'js'));
    }

    // ---- the scanner itself ----

    /** @return list<array{line: int, what: string}> one hit per line */
    private static function scan(string $source, string $kind): array
    {
        $lines = explode("\n", self::withoutComments($source, $kind));
        $forms = [
            'number_format( on money' => '/\bnumber_format\s*\(/',
            '/ 100 or * 100 on money' => '/[\/*]\s*100(?![\d.\w])|(?<![\d.\w])100\s*[\/*](?!\/)/',
            'intdiv( by 100 or % 100 on money' => '/\bintdiv\s*\([^;]*,\s*100\s*\)|%\s*100(?![\d.\w])/',
            'a float format (%.Nf / toFixed) on money' => '/%\.\d+f|\.toFixed\s*\(|toLocaleString\s*\(|Intl\.NumberFormat/',
            'decimalValue() . " " . code on money' => '/decimalValue\(\)\s*\.\s*([\'"]) \1\s*\./',
        ];
        $hits = [];

        foreach ($lines as $i => $line) {
            foreach ($forms as $what => $pattern) {
                if (preg_match($pattern, $line) === 1 && preg_match(self::MONEY, implode(' ', array_slice($lines, max(0, $i - 1), 3))) === 1) {
                    $hits[] = ['line' => $i + 1, 'what' => $what];

                    break;
                }
            }
        }

        return $hits;
    }

    /** The source with every comment blanked and the line count kept. */
    private static function withoutComments(string $source, string $kind): string
    {
        $blank = static fn (string $text): string => (string) preg_replace('/[^\n]/', '', $text);

        if ($kind === 'php') {
            $out = '';

            foreach (token_get_all($source) as $token) {
                $out .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? $blank($token[1]) : $token[1]) : $token;
            }

            return $out;
        }

        $source = (string) preg_replace_callback('/\{\{--.*?--\}\}|<!--.*?-->|\/\*.*?\*\//s', static fn (array $m): string => $blank($m[0]), $source);

        return (string) preg_replace('/(^|\s)\/\/[^\n]*/', '$1', $source);
    }

    /** @return array<string, array{0: string, 1: string}> relative path => [kind, source] */
    private function sources(): array
    {
        $sources = [];
        $roots = [
            ['php', base_path('app'), 'php'],
            ['php', base_path('routes'), 'php'],
            ['php', base_path('config'), 'php'],
            ['blade', base_path('resources/views'), 'php'],
            ['js', base_path('resources/js'), 'js'],
            ...array_map(static fn (string $dir): array => ['php', $dir, 'php'], glob(base_path('packages/EasyCo/*/src'))),
        ];

        foreach ($roots as [$kind, $root, $extension]) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === $extension) {
                    $sources[str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1))] = [$kind, (string) file_get_contents($file->getPathname())];
                }
            }
        }

        $this->assertGreaterThan(500, count($sources), 'the scan found almost no file: the scanner is broken');
        $this->assertNotEmpty(array_filter($sources, static fn (array $s): bool => $s[0] === 'blade'), 'no Blade view was read');
        $this->assertNotEmpty(array_filter($sources, static fn (array $s): bool => $s[0] === 'js'), 'no script was read');

        return $sources;
    }
}
