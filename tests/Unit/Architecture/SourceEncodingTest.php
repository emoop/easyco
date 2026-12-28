<?php

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * FIX-1: every PHP, Blade, JS and lang file of the application is valid UTF-8. A stray Windows-1252 byte (an em dash typed as 0x97 in a comment of OrderEditor.php went unseen for a long time) is
 * not a PHP error, but it breaks tools that read the file as UTF-8 (diffs, the scanners of the architecture tests, an editor's save). The scan covers `app/`, `resources/`, `lang/` and the `src/` of
 * every package; the check is tested on its own.
 */
class SourceEncodingTest extends TestCase
{
    private const EXTENSIONS = ['php', 'js', 'mjs'];

    public function test_every_source_file_is_valid_utf8(): void
    {
        $roots = [base_path('app'), base_path('resources'), base_path('lang'), ...glob(base_path('packages/EasyCo/*/src'))];
        $checked = 0;
        $bad = [];

        foreach ($roots as $root) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                if (! in_array($file->getExtension(), self::EXTENSIONS, true) || str_contains(str_replace('\\', '/', $file->getPathname()), '/node_modules/')) {
                    continue;
                }

                $checked++;
                $line = self::firstBadLine((string) file_get_contents($file->getPathname()));

                if ($line !== null) {
                    $bad[] = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1)).':'.$line;
                }
            }
        }

        $this->assertGreaterThan(500, $checked, 'the scan found almost no file: the scanner is broken');
        $this->assertSame([], $bad, 'a file holds a byte that is not valid UTF-8 (a Windows-1252 dash or quote?): re-type the character');
    }

    public function test_the_check_finds_a_bad_byte_and_the_line_it_is_on(): void
    {
        $this->assertSame(3, self::firstBadLine("<?php\n// fine — and fine\n// the caller's \x97 OrderLineEditor\n"));
        $this->assertSame(1, self::firstBadLine("\xff\xfe"));
        $this->assertSame(2, self::firstBadLine("ok\n\xc3\x28 truncated sequence\n"));
    }

    public function test_the_check_passes_valid_utf8(): void
    {
        $this->assertNull(self::firstBadLine("<?php\n// — „кирилица“ ‘quotes’ ✓\n"));
        $this->assertNull(self::firstBadLine(''));
    }

    /** The number of the first line that is not valid UTF-8, or null. */
    private static function firstBadLine(string $source): ?int
    {
        if (mb_check_encoding($source, 'UTF-8')) {
            return null;
        }

        foreach (explode("\n", $source) as $i => $line) {
            if (! mb_check_encoding($line, 'UTF-8')) {
                return $i + 1;
            }
        }

        return null;
    }
}
