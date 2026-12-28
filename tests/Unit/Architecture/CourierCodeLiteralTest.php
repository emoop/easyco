<?php

namespace Tests\Unit\Architecture;

use App\Couriers\CourierDirectory;
use EasyCo\CourierBoxNow\BoxNowDescriptor;
use EasyCo\CourierEcont\EcontDescriptor;
use EasyCo\CourierSpeedy\SpeedyDescriptor;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * VAL-2c (validation-architecture.md §3.1, «Courier code»): the code of an integrated courier (`boxnow`, `econt`, `speedy`) is written as a string literal in ONE place of the core,
 * `CourierDirectory` (its constants BOXNOW, ECONT, SPEEDY), and in the courier packages themselves. Everywhere else in `app/`, `config/`, `routes/`, the Blade views and the other
 * packages' `src/` the code is read through those constants, and a code GUESSED from stored text goes through `CourierDirectory::canonicalCode()`. A new literal fails here until
 * someone uses the constant (or, with a reason, pins the file below). The scanner is tested on its own, further down.
 *
 * `resources/js` is scanned too (FIX-1): a script cannot read a PHP constant, so the page gives it the codes it needs (the checkout's map dialog carries `data-couriers`: code -> the shape of
 * that courier's map message, built from the constants). NOT covered: the language files (their keys are the codes, not comparisons).
 */
class CourierCodeLiteralTest extends TestCase
{
    /** file => the literals it may hold, and why. Empty on purpose: a courier code in the core is a constant of CourierDirectory. */
    private const PINNED = [
        'app/Couriers/CourierDirectory.php' => 3, // THE constants BOXNOW, ECONT, SPEEDY
    ];

    private const COURIER_PACKAGES = ['CourierBoxNow', 'CourierEcont', 'CourierSpeedy'];

    /** @return array<string, int> file => number of literals, for every source that holds one */
    private function found(): array
    {
        $found = [];
        $scanned = 0;

        foreach ($this->sources() as $path => $source) {
            $scanned++;
            $hits = match (true) {
                str_ends_with($path, '.blade.php') => CourierCodeLiteralScanner::inBlade($source),
                str_ends_with($path, '.js') => CourierCodeLiteralScanner::inJs($source),
                default => CourierCodeLiteralScanner::inPhp($source),
            };

            if ($hits !== []) {
                $found[$path] = count($hits);
            }
        }

        $this->assertGreaterThan(500, $scanned, 'the scan found almost no file: the scanner is broken');
        ksort($found);

        return $found;
    }

    /** @return array<string, string> relative path => source */
    private function sources(): array
    {
        $sources = [];
        $roots = [base_path('app'), base_path('config'), base_path('routes'), base_path('resources/views'), base_path('resources/js'), ...glob(base_path('packages/EasyCo/*/src'))];

        foreach ($roots as $root) {
            if (preg_match('~packages/EasyCo/('.implode('|', self::COURIER_PACKAGES).')/src$~', str_replace('\\', '/', $root)) === 1) {
                continue;
            }

            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                if (in_array($file->getExtension(), ['php', 'js'], true)) {
                    $sources[str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1))] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        return $sources;
    }

    public function test_a_courier_code_is_a_string_literal_only_in_the_directory_and_the_courier_packages(): void
    {
        $this->assertSame(self::PINNED, $this->found(), 'a courier code written as a literal outside CourierDirectory: use CourierDirectory::BOXNOW / ECONT / SPEEDY (a code read from stored text: CourierDirectory::canonicalCode())');
    }

    public function test_the_directory_constants_are_the_codes_the_courier_packages_register_under(): void
    {
        $this->assertSame([BoxNowDescriptor::CODE, EcontDescriptor::CODE, SpeedyDescriptor::CODE], [CourierDirectory::BOXNOW, CourierDirectory::ECONT, CourierDirectory::SPEEDY]);
        $this->assertSame(CourierCodeLiteralScanner::CODES, [CourierDirectory::BOXNOW, CourierDirectory::ECONT, CourierDirectory::SPEEDY], 'the scanner looks for the same three');
    }

    // ---- the scanner itself ---------------------------------------------------------------------------------------------------------

    public function test_the_scanner_finds_a_courier_code_written_as_a_whole_literal(): void
    {
        $source = <<<'PHP'
<?php
if ($courier === 'boxnow') {}
$map = ["econt" => 1, 'speedy' => 2];
in_array($code, ['Speedy'], true);
match ($c) { 'ECONT' => 1 };
PHP;

        $this->assertSame([2, 3, 3, 4, 5], array_column(CourierCodeLiteralScanner::inPhp($source), 'line'));
        $this->assertSame(["'boxnow'", '"econt"', "'speedy'", "'Speedy'", "'ECONT'"], array_column(CourierCodeLiteralScanner::inPhp($source), 'literal'));
    }

    public function test_the_scanner_ignores_longer_texts_comments_and_the_constants(): void
    {
        $source = <<<'PHP'
<?php
// $courier === 'boxnow'
/** the code 'econt' is a docblock */
# 'speedy'
$a = 'speedy_site_id';
$b = 'couriers.names.boxnow';
$c = 'boxnow.bg';
$d = 'BOX NOW';
$e = "the code is boxnow";
$f = CourierDirectory::BOXNOW;
$g = $courier . 'econt-office';
$h = 'boxnow ';
PHP;

        $this->assertSame([], CourierCodeLiteralScanner::inPhp($source));
    }

    public function test_the_scanner_reads_a_blade_view_without_its_comments(): void
    {
        $view = <<<'BLADE'
{{-- the SMS line is BOX NOW's own: 'boxnow' --}}
@if ($courier === 'boxnow')
    <p>{{ __('shipments.block.sms') }}</p>
@endif
{{-- one
     two 'speedy' --}}
<div data-x="econt">{{ $x === "Speedy" }}</div>
@if ($courier === \App\Couriers\CourierDirectory::BOXNOW) @endif
<a href="https://boxnow.bg/">boxnow</a>
BLADE;

        $this->assertSame([2, 7, 7], array_column(CourierCodeLiteralScanner::inBlade($view), 'line'));
        $this->assertSame(["'boxnow'", '"econt"', '"Speedy"'], array_column(CourierCodeLiteralScanner::inBlade($view), 'literal'));
    }

    public function test_the_scanner_reads_a_javascript_file_without_its_comments(): void
    {
        $script = <<<'JS'
// carrier === 'boxnow' in a line comment
/* a block 'econt'
   'speedy' */
if (carrier === 'boxnow') {}
var url = 'https://x.test/a' + "econt"; // 'speedy' here is a comment
var map = { boxnow: 1, 'speedy': 2 };
var ok = 'boxnow.bg' + 'speedy_site_id' + codes.boxnow + shapes[carrier];
JS;

        $this->assertSame([4, 5, 6], array_column(CourierCodeLiteralScanner::inJs($script), 'line'));
        $this->assertSame(["'boxnow'", '"econt"', "'speedy'"], array_column(CourierCodeLiteralScanner::inJs($script), 'literal'));
    }
}
