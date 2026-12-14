<?php

/**
 * CI-1: splits the PHPUnit suite into shards by test FILE, deterministically.
 *
 *   php scripts/ci/shard.php --verify [--shards=8]
 *       the shards together must be exactly the full list, each file once; prints the file count and the measured seconds of every shard; exit 1 otherwise
 *   php scripts/ci/shard.php --record=junit-1.xml[,junit-2.xml...]
 *       rewrites scripts/ci/test-durations.json (seconds per test file) from JUnit logs, e.g. the junit-shard-N artifacts of one CI run
 *   php scripts/ci/shard.php --shard=K [--shards=8] [--limit=N] [--config=PATH]
 *       writes a PHPUnit config (the project's phpunit.xml with <testsuites> replaced by the shard's files) to PATH
 *       (default phpunit.shard.xml) and prints the shard's files count; --limit keeps only the first N files (a local smoke run)
 *   php scripts/ci/shard.php --list
 *       prints the full sorted list
 *
 * The list = every *Test.php under the directories of phpunit.xml's testsuites (the same rule PHPUnit uses), sorted by path.
 * PERF-T1: the shards are balanced by MEASURED TIME (test-durations.json), not by file count: the longest files first, each into
 * the shard with the least time so far. A file with no measurement weighs the median file. The files of one shard run in path order.
 * A stale or missing durations file only makes the shards less even; it never drops a file.
 */
// CI-2: the two functions below are also called by tests/Unit/Ci/ShardCoverageTest.php, which includes this file: only a run of the script itself goes on to the command line part.
// (function declarations are hoisted, so they exist even though this return comes first)
if (! isset($argv[0]) || realpath($argv[0]) !== realpath(__FILE__)) {
    return;
}

$root = dirname(__DIR__, 2);
$options = getopt('', ['verify', 'list', 'shard:', 'shards:', 'limit:', 'config:', 'record:']);
$shards = max(1, (int) ($options['shards'] ?? 8));

/** @return list<string> the sorted *Test.php files (paths relative to the root, forward slashes) */
function suiteFiles(string $root): array
{
    $xml = simplexml_load_file($root.'/phpunit.xml');
    $files = [];
    foreach ($xml->testsuites->testsuite as $suite) {
        foreach ($suite->directory as $directory) {
            $pattern = $root.'/'.trim((string) $directory, '/');
            $suffix = (string) ($directory['suffix'] ?? 'Test.php');
            // a directory may be a glob (packages/EasyCo/*/tests), the way PHPUnit reads it
            foreach (glob($pattern, GLOB_ONLYDIR) ?: [] as $path) {
                $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    if ($file->isFile() && str_ends_with($file->getFilename(), $suffix)) {
                        $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                    }
                }
            }
        }
        foreach ($suite->file as $file) {
            $files[] = trim((string) $file);
        }
    }
    $files = array_values(array_unique($files));
    sort($files, SORT_STRING);

    return $files;
}

/** @return array<string, float> test file => measured seconds */
function testDurations(): array
{
    $json = is_file(__DIR__.'/test-durations.json') ? json_decode((string) file_get_contents(__DIR__.'/test-durations.json'), true) : null;

    return is_array($json) ? array_map('floatval', $json) : [];
}

/**
 * A file that measures (almost) nothing still costs its loading: without a floor all of them would land in the one lightest shard.
 *
 * @param list<string> $all
 * @return array<string, float> every file of $all => its weight (the median measurement when it has none, never under 0.2 s)
 */
function fileWeights(array $all): array
{
    $durations = testDurations();
    $known = array_values($durations);
    sort($known);
    $median = $known === [] ? 1.0 : $known[intdiv(count($known), 2)];

    $weights = [];
    foreach ($all as $file) {
        $weights[$file] = max(0.2, $durations[$file] ?? $median);
    }

    return $weights;
}

/** @param list<string> $all @return list<string> the files of shard $k (1-based), in path order */
function shardOf(array $all, int $k, int $shards): array
{
    $weights = fileWeights($all);
    $order = $all;
    usort($order, static fn (string $a, string $b): int => [$weights[$b], $a] <=> [$weights[$a], $b]);

    $loads = array_fill(0, $shards, 0.0);
    $counts = array_fill(0, $shards, 0);
    $mine = [];
    foreach ($order as $file) {
        // the lightest shard; on equal time the one with fewer files, then the first one
        $target = 0;
        for ($i = 1; $i < $shards; $i++) {
            if ([$loads[$i], $counts[$i]] < [$loads[$target], $counts[$target]]) {
                $target = $i;
            }
        }
        $loads[$target] += $weights[$file];
        $counts[$target]++;
        $target === $k - 1 && $mine[] = $file;
    }
    sort($mine, SORT_STRING);

    return $mine;
}

/**
 * @param list<string> $logs JUnit XML files
 * @param list<string> $all the suite's files: nothing else is recorded
 * @return array<string, float> file => seconds (one decimal), sorted by file
 */
function durationsFrom(string $root, array $logs, array $all): array
{
    $known = array_fill_keys($all, true);
    $seconds = [];
    foreach ($logs as $log) {
        $xml = simplexml_load_file($log);
        foreach ($xml === false ? [] : $xml->xpath('//testcase') as $case) {
            // CI writes the runner's absolute path: keep the part from tests/ or packages/ on
            $path = str_replace('\\', '/', (string) $case['file']);
            $path = preg_replace('~^.*?/((?:tests/(?:Unit|Feature)|packages/EasyCo/[^/]+/tests)/.*)$~', '$1', $path);
            if (isset($known[$path])) {
                $seconds[$path] = ($seconds[$path] ?? 0.0) + (float) $case['time'];
            }
        }
    }
    ksort($seconds, SORT_STRING);

    return array_map(static fn (float $s): float => round($s, 1), $seconds);
}

$all = suiteFiles($root);

if (isset($options['list'])) {
    echo implode("\n", $all), "\n";
    exit(0);
}

if (isset($options['record'])) {
    $seconds = durationsFrom($root, explode(',', (string) $options['record']), $all);
    if ($seconds === []) {
        fwrite(STDERR, "no test file of the suite was found in the JUnit log(s): nothing written\n");
        exit(1);
    }
    file_put_contents(__DIR__.'/test-durations.json', json_encode($seconds, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    echo 'recorded '.count($seconds).' of '.count($all).' files, '.round(array_sum($seconds))." s of tests\n";
    exit(0);
}

if (isset($options['verify'])) {
    $merged = [];
    $counts = [];
    $times = [];
    $weights = fileWeights($all);
    for ($k = 1; $k <= $shards; $k++) {
        $part = shardOf($all, $k, $shards);
        $counts[] = count($part);
        $times[] = round(array_sum(array_intersect_key($weights, array_flip($part))));
        $merged = array_merge($merged, $part);
    }
    sort($merged, SORT_STRING);
    $ok = $all !== [] && $merged === $all && count($merged) === count(array_unique($merged));
    echo 'files: '.count($all).' | shards: '.implode(' + ', $counts)."\n";
    echo 'measured seconds per shard: '.implode(', ', $times).' | without a measurement: '.count(array_diff($all, array_keys(testDurations())))." files\n";
    echo $ok ? "OK\n" : "FAIL: the shards are not exactly the full list\n";
    exit($ok ? 0 : 1);
}

$k = (int) ($options['shard'] ?? 0);
if ($k < 1 || $k > $shards) {
    fwrite(STDERR, "usage: php scripts/ci/shard.php --verify | --list | --record=junit.xml | --shard=K [--shards=8] [--limit=N] [--config=PATH]\n");
    exit(2);
}

$mine = shardOf($all, $k, $shards);
isset($options['limit']) && $mine = array_slice($mine, 0, max(0, (int) $options['limit']));

$config = file_get_contents($root.'/phpunit.xml');
$list = '<testsuites><testsuite name="Shard '.$k.'">'.implode('', array_map(
    static fn (string $f): string => '<file>'.htmlspecialchars($f, ENT_XML1).'</file>',
    $mine,
)).'</testsuite></testsuites>';
$out = preg_replace('~<testsuites>.*?</testsuites>~s', $list, $config, 1, $replaced);
if ($replaced !== 1) {
    fwrite(STDERR, "phpunit.xml has no <testsuites> block to replace\n");
    exit(1);
}
file_put_contents($options['config'] ?? $root.'/phpunit.shard.xml', $out);
echo 'shard '.$k.'/'.$shards.': '.count($mine)." files\n";
