<?php

namespace Tests\Unit\Hooks;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * ORD-H2 (courier-integration-design.md §15.13.3 R7): every `order.*` / `shipment.*` hook that app/ fires has a row in the Hook
 * Reference of extensibility-design-and-hooks.md §3. The rule of that document ("add a row in the same commit") is only a rule until a
 * test holds it: a name fired without a row fails here. `shipment.*` rows arrive with COUR-3a; until a call site exists nothing is asked.
 *
 * Plain text scan, no application: a file that calls Hook::fire / Hook::apply / AfterCommit::fire contributes the quoted `order.x` /
 * `shipment.x` names on its non-comment lines (a hook name is passed as a literal, also through a helper's argument).
 */
class HookReferenceCoverageTest extends TestCase
{
    private const DOC = 'packages/EasyCo/documents/extensibility-design-and-hooks.md';

    /** @return list<string> */
    private function documented(): array
    {
        $text = (string) file_get_contents(dirname(__DIR__, 3).'/'.self::DOC);
        preg_match_all('/^\| `((?:order|shipment)\.[a-z_]+)` \|/m', $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** @return array<string, string> hook name => the first file that fires it */
    private function fired(): array
    {
        $fired = [];
        $root = dirname(__DIR__, 3).'/app';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            if (preg_match('/Hook::(?:fire|apply)\(|AfterCommit::fire\(/', $source) !== 1) {
                continue;
            }

            foreach (preg_split('/\R/', $source) ?: [] as $line) {
                $trimmed = ltrim($line);

                if ($trimmed === '' || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '#')) {
                    continue;
                }

                if (preg_match_all("/'((?:order|shipment)\.[a-z_]+)'/", $line, $names) > 0) {
                    foreach ($names[1] as $name) {
                        $fired[$name] ??= substr($file->getPathname(), strlen($root) + 1);
                    }
                }
            }
        }

        ksort($fired);

        return $fired;
    }

    public function test_every_order_and_shipment_hook_fired_in_app_has_a_row_in_the_hook_reference(): void
    {
        $documented = $this->documented();
        $fired = $this->fired();

        $this->assertNotSame([], $documented, 'the Hook Reference table was found');
        $this->assertNotSame([], $fired, 'the scan found the fired hooks');
        $this->assertContains('order.status_changed', array_keys($fired), 'the scan sees a known hook');

        $missing = [];

        foreach ($fired as $name => $file) {
            if (! in_array($name, $documented, true)) {
                $missing[] = $name.' (fired in '.$file.')';
            }
        }

        $this->assertSame([], $missing, 'a hook that app/ fires has no row in the Hook Reference of '.self::DOC);
    }
}
