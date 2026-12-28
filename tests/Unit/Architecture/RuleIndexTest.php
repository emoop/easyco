<?php

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

/**
 * DOC-1: «Where is the rule for X?» (packages/EasyCo/documents/rule-index.md) is a table of questions, each with the door that owns the rule and the test that pins it. It stays true
 * because this test reads it:
 *  a) every class, `Class::method` and `Class::CONSTANT` named as a door exists (a short class name is looked for under `app/` and `packages/EasyCo/*` + `/src`; a name two classes share must be
 *     written in full), every `.md` named exists, and every test named as «Pinned by» is a class under `tests/` or `packages/EasyCo/*` + `/tests`;
 *  b) every test that validation-architecture.md §6 lists as «in force» is in the index, and every architecture test (tests/Unit/Architecture) the index names is in §6 — a new door cannot
 *     be added without its index line, nor an index line without its registered test;
 *  c) the module guide's «Before you write a rule» names only doors that are in the index AND in the module API list (module-api.md §3);
 *  d) the reader of the table is tested on its own, further down.
 */
class RuleIndexTest extends TestCase
{
    private const DOCS = 'packages/EasyCo/documents/';

    private const CLASS_TOKEN = '/^[A-Z][A-Za-z0-9_\\\\]*$/';

    private const MEMBER_TOKEN = '/^[A-Z][A-Za-z0-9_\\\\]*::[A-Za-z_][A-Za-z0-9_]*$/';

    private const TEST_TOKEN = '/^[A-Z][A-Za-z0-9_]*Test$/';

    /** @var array<string, list<string>>|null short class name => full names */
    private static ?array $classes = null;

    /** @var array<string, list<string>>|null test class name => paths */
    private static ?array $tests = null;

    private static function root(): string
    {
        return str_replace('\\', '/', dirname(__DIR__, 3));
    }

    private static function doc(string $name): string
    {
        return (string) file_get_contents(self::root().'/'.self::DOCS.$name);
    }

    // ---- reading the tables --------------------------------------------------------------------------------------------------------

    /** @return list<string> the cells of a table row, trimmed, or [] when the line is not a data row */
    public static function cells(string $line): array
    {
        $line = trim($line);

        if ($line === '' || $line[0] !== '|' || preg_match('/^\|[\s\-|:]+\|?$/', $line) === 1) {
            return [];
        }

        return array_map('trim', explode('|', trim($line, '|')));
    }

    /** @return list<string> the `backticked` pieces of a cell */
    public static function tokens(string $cell): array
    {
        preg_match_all('/`([^`]+)`/', $cell, $found);

        return $found[1];
    }

    /**
     * The data rows of the index: [line, question, doors (tokens), tests (tokens)]. The header rows («Question | The door | Pinned by») are not data.
     *
     * @return list<array{line: int, question: string, doors: list<string>, tests: list<string>, cells: int}>
     */
    public static function indexRows(string $markdown): array
    {
        $rows = [];

        foreach (explode("\n", $markdown) as $i => $line) {
            $cells = self::cells($line);

            if ($cells === [] || $cells[0] === 'Question') {
                continue;
            }

            $rows[] = ['line' => $i + 1, 'question' => $cells[0], 'doors' => self::tokens($cells[1] ?? ''), 'tests' => self::tokens($cells[2] ?? ''), 'cells' => count($cells)];
        }

        return $rows;
    }

    /** @return array<string, string> test name => status cell, for every row of §6 of validation-architecture.md whose status is «in force» */
    public static function inForceTests(string $markdown): array
    {
        $section = (string) preg_replace('/^.*?\n## 6\. /s', '', $markdown);
        $section = (string) preg_replace('/\n## 7\. .*$/s', '', $section);
        $found = [];

        foreach (explode("\n", $section) as $line) {
            $cells = self::cells($line);

            if (count($cells) < 3 || ! str_starts_with($cells[2], 'in force')) {
                continue;
            }

            foreach ([...self::tokens($cells[0]), ...self::tokens($cells[2])] as $token) {
                if (preg_match(self::TEST_TOKEN, $token) === 1) {
                    $found[$token] = $cells[2];
                }
            }
        }

        return $found;
    }

    // ---- looking names up ----------------------------------------------------------------------------------------------------------

    /** @return array<string, list<string>> */
    private static function classes(): array
    {
        if (self::$classes !== null) {
            return self::$classes;
        }

        $roots = [self::root().'/app', ...(glob(self::root().'/packages/EasyCo/*/src', GLOB_ONLYDIR) ?: [])];
        $map = [];

        foreach ($roots as $root) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                if (preg_match('/^namespace\s+([^;]+);/m', $source, $ns) === 1) {
                    $map[$file->getBasename('.php')][] = trim($ns[1]).'\\'.$file->getBasename('.php');
                }
            }
        }

        return self::$classes = $map;
    }

    /** @return array<string, list<string>> */
    private static function tests(): array
    {
        if (self::$tests !== null) {
            return self::$tests;
        }

        $roots = [self::root().'/tests', ...(glob(self::root().'/packages/EasyCo/*/tests', GLOB_ONLYDIR) ?: [])];
        $map = [];

        foreach ($roots as $root) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php') {
                    $map[$file->getBasename('.php')][] = str_replace('\\', '/', substr($file->getPathname(), strlen(self::root()) + 1));
                }
            }
        }

        return self::$tests = $map;
    }

    /** @return array{0: ?string, 1: ?string} [the full class name, or null; the problem, or null] */
    private static function resolve(string $class): array
    {
        if (str_contains($class, '\\')) {
            return [ltrim($class, '\\'), null];
        }

        $candidates = array_values(array_unique(self::classes()[$class] ?? []));

        if ($candidates === []) {
            return [null, "class «{$class}» does not exist under app/ or packages/EasyCo/*/src"];
        }

        if (count($candidates) > 1) {
            return [null, "class name «{$class}» is shared by ".implode(', ', $candidates).': write the full name'];
        }

        return [$candidates[0], null];
    }

    /** The problem with one door token, or null when it is fine (a token that is not a name, such as `now()`, is plain text). */
    private static function doorProblem(string $token): ?string
    {
        if (str_ends_with($token, '.md')) {
            return is_file(self::root().'/'.self::DOCS.$token) ? null : "document «{$token}» does not exist";
        }

        $isMember = preg_match(self::MEMBER_TOKEN, $token) === 1;

        if (! $isMember && preg_match(self::CLASS_TOKEN, $token) !== 1) {
            return null;
        }

        [$class, $member] = $isMember ? explode('::', $token, 2) : [$token, null];
        [$full, $problem] = self::resolve($class);

        if ($problem !== null) {
            return $problem;
        }

        if (! class_exists($full) && ! interface_exists($full) && ! enum_exists($full) && ! trait_exists($full)) {
            return "class «{$full}» cannot be loaded";
        }

        if ($member === null) {
            return null;
        }

        $reflection = new ReflectionClass($full);

        if ($reflection->hasMethod($member) && $reflection->getMethod($member)->isPublic()) {
            return null;
        }

        if ($reflection->hasConstant($member) && ($reflection->getReflectionConstant($member)?->isPublic() ?? false)) {
            return null;
        }

        return "«{$full}» has no public method or constant «{$member}»";
    }

    /**
     * Every problem of the index text (a): a door or a test that is not real, a row that is not three cells, a row with no door or no test.
     *
     * @return list<string>
     */
    public static function problems(string $markdown): array
    {
        $problems = [];

        foreach (self::indexRows($markdown) as $row) {
            $where = "line {$row['line']} («{$row['question']}»)";

            if ($row['cells'] !== 3) {
                $problems[] = "{$where}: a row has three cells (question, door, pinned by), this has {$row['cells']}";
            }

            if ($row['doors'] === []) {
                $problems[] = "{$where}: names no door";
            }

            foreach ($row['doors'] as $door) {
                if (($problem = self::doorProblem($door)) !== null) {
                    $problems[] = "{$where}: {$problem}";
                }
            }

            if ($row['tests'] === []) {
                $problems[] = "{$where}: names no test";
            }

            foreach ($row['tests'] as $test) {
                if (preg_match(self::TEST_TOKEN, $test) !== 1) {
                    $problems[] = "{$where}: «{$test}» is not a test class name";
                } elseif (! isset(self::tests()[$test])) {
                    $problems[] = "{$where}: test «{$test}» does not exist under tests/ or packages/EasyCo/*/tests";
                }
            }
        }

        return $problems;
    }

    // ---- the checks ----------------------------------------------------------------------------------------------------------------

    public function test_every_door_member_and_test_the_index_names_exists(): void
    {
        $markdown = self::doc('rule-index.md');

        $this->assertGreaterThan(30, count(self::indexRows($markdown)), 'the index has its rows: the reader of the table is broken');
        $this->assertSame([], self::problems($markdown), 'rule-index.md names something that does not exist');
    }

    public function test_the_index_and_the_registered_architecture_tests_are_the_same_list(): void
    {
        $index = [];

        foreach (self::indexRows(self::doc('rule-index.md')) as $row) {
            foreach ($row['tests'] as $test) {
                $index[$test] = true;
            }
        }

        $registered = self::inForceTests(self::doc('validation-architecture.md'));

        $this->assertGreaterThan(30, count($registered), '§6 has its «in force» tests: the reader of the table is broken');
        $this->assertSame([], array_values(array_diff(array_keys($registered), array_keys($index))), 'a test «in force» in validation-architecture.md §6 has no line in rule-index.md');

        $architecture = array_values(array_filter(array_keys($index), static fn (string $test): bool => in_array('tests/Unit/Architecture/'.$test.'.php', self::tests()[$test] ?? [], true)));

        $this->assertSame([], array_values(array_diff($architecture, array_keys($registered))), 'an architecture test named in rule-index.md is not «in force» in validation-architecture.md §6');
    }

    public function test_the_module_guide_names_only_doors_that_are_in_the_index_and_in_the_module_api_list(): void
    {
        $guide = self::doc('module-guide.md');

        $this->assertSame(1, preg_match('/\n### Before you write a rule\n(.*?)(?=\n#|\n---)/s', $guide, $section), 'module-guide.md has the section «Before you write a rule»');
        $this->assertStringContainsString('(rule-index.md)', $section[1], 'the section links the index');

        $named = array_values(array_filter(self::tokens($section[1]), static fn (string $t): bool => preg_match(self::MEMBER_TOKEN, $t) === 1 || preg_match(self::CLASS_TOKEN, $t) === 1));

        $this->assertNotSame([], $named, 'the section lists the doors a module may call');

        $indexDoors = [];

        foreach (self::indexRows(self::doc('rule-index.md')) as $row) {
            foreach ($row['doors'] as $door) {
                $indexDoors[$door] = true;
            }
        }

        $this->assertSame(1, preg_match('/```module-api\n(.*?)\n```/s', self::doc('module-api.md'), $block), 'module-api.md has its list');
        $api = array_flip(array_filter(array_map('trim', explode("\n", $block[1])), static fn (string $l): bool => $l !== '' && $l[0] !== '#'));

        foreach ($named as $door) {
            $this->assertArrayHasKey($door, $indexDoors, "«{$door}» is named in the module guide but is not a door of rule-index.md");

            [$class, $member] = str_contains($door, '::') ? explode('::', $door, 2) : [$door, null];
            [$full, $problem] = self::resolve($class);

            $this->assertNull($problem, (string) $problem);
            $this->assertArrayHasKey($full.($member === null ? '' : '::'.$member), $api, "«{$door}» is named in the module guide but is not in the list of module-api.md §3: a module may not call it");
        }
    }

    // ---- the reader itself ---------------------------------------------------------------------------------------------------------

    public function test_the_reader_finds_a_missing_class_a_missing_method_a_missing_test_and_a_missing_document(): void
    {
        $table = <<<'MD'
| Question | The door | Pinned by |
|---|---|---|
| a real door | `PhoneKeys::for`, `now()` | `PhoneNumberDoorTest` |
| a missing class | `NoSuchDoorClass` | `PhoneNumberDoorTest` |
| a missing method | `PhoneKeys::noSuchMethod` | `PhoneNumberDoorTest` |
| a missing constant | `Quantities::NO_SUCH_CAP` | `QuantityDoorTest` |
| a missing test | `PhoneKeys` | `GhostDoorTest` |
| a missing document | `no-such-page.md` | `RuleIndexTest` |
| two cells only | `PhoneKeys` |
| nothing named | plain words | plain words |
MD;

        $problems = self::problems($table);
        $text = implode("\n", $problems);

        $this->assertStringNotContainsString('a real door', $text, 'a door that exists, and plain text such as now(), is fine');
        $this->assertStringContainsString('class «NoSuchDoorClass» does not exist', $text);
        $this->assertStringContainsString('has no public method or constant «noSuchMethod»', $text);
        $this->assertStringContainsString('has no public method or constant «NO_SUCH_CAP»', $text);
        $this->assertStringContainsString('test «GhostDoorTest» does not exist', $text);
        $this->assertStringContainsString('document «no-such-page.md» does not exist', $text);
        $this->assertStringContainsString('(«two cells only»): a row has three cells', $text);
        $this->assertStringContainsString('(«nothing named»): names no door', $text);
        $this->assertStringContainsString('(«nothing named»): names no test', $text);
        $this->assertCount(9, $problems, $text);
    }

    public function test_the_reader_of_the_registry_takes_only_the_rows_that_are_in_force(): void
    {
        $markdown = <<<'MD'
## 5. Before

| Test | Forbids | Status |
|---|---|---|
| `OutsideSixTest` | x | in force |

## 6. How the rules are enforced

| Test | Forbids | Status |
|---|---|---|
| `OneTest`, `TwoTest` | a thing | in force (X-1) |
| date pickers | a picker | planned, VAL-4 |
| `PlannedTest` | later | planned |
| views | a number | in force (VAL-4e, `ViaStatusTest`) |
| `MediaTest` (`tests/Feature/Media/`) | a kind | in force (SEC-5f) |

## 7. Adding a new rule

| `AfterSixTest` | x | in force |
MD;

        $this->assertSame(['OneTest', 'TwoTest', 'ViaStatusTest', 'MediaTest'], array_keys(self::inForceTests($markdown)));
    }
}
