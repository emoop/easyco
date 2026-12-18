<?php

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** VAL-3: the sources the three door tests read: `app/`, `routes/`, `config/` and the `src/` of every package (the Blade views hold no PHP rule, they are not read). */
trait ValueDoorSources
{
    /** @return array<string, string> relative path => source */
    private function doorSources(): array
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

    /**
     * @param  callable(string): list<array{line: int, what: string}>  $scan
     * @return array<string, int> file => number of hits
     */
    private function doorHits(callable $scan): array
    {
        $found = [];

        foreach ($this->doorSources() as $path => $source) {
            $hits = $scan($source);

            if ($hits !== []) {
                $found[$path] = count($hits);
            }
        }

        ksort($found);

        return $found;
    }
}
