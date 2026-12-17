<?php

namespace App\Modules\Check;

use App\Support\Scan\PackageSourceScanner;

/**
 * VAL-2e: a module never writes a table of the core and never changes its schema (module-api.md §2 rule 4): its own data lives in tables of its own (a prefix it chose), made by its own
 * migrations. Read off the tokenizer, with the SAME scanner the core's RawTableWriteTest uses (`PackageSourceScanner::writes()`): the core's tables are those its migrations create (the
 * packages' and the app's), its models those that map them.
 *
 *   table.write   `DB::table('<core table>')->insert / update / delete / …`, `DB::statement('UPDATE <core table> …')`, `CoreModel::create / save / delete …`
 *   table.schema  `Schema::create / table / drop / dropIfExists / rename / dropColumns` on a core table, or `ALTER / DROP / CREATE / RENAME / TRUNCATE TABLE <core table>` in a string
 *   table.read    `DB::table('<core table>')` read directly (rule 4: a module reaches the core through the listed classes, not through its tables)
 *
 * LIMITS: a table name built from pieces or taken from a variable is not seen (the scanner reports it as unresolved, never as a hit); a call through `app('db')`, or a query the module
 * builds from strings, is not seen; a Blade view is not read. The fence for a module installed from outside is the API, the review and the licence, not this scan.
 */
final class CoreTableChecker
{
    private const SCHEMA_METHODS = ['create', 'table', 'drop', 'dropIfExists', 'rename', 'dropColumns'];

    /** @var list<string> */
    private array $tables;

    /** @var array<string, string> */
    private array $models;

    public function __construct(private readonly string $coreRoot)
    {
        $this->tables = array_values(array_unique([...PackageSourceScanner::tables($coreRoot), ...PackageSourceScanner::appTables($coreRoot)]));
        sort($this->tables);
        $this->models = [...PackageSourceScanner::models($coreRoot), ...$this->appModels($coreRoot)];
    }

    /** @return list<string> */
    public function tables(): array
    {
        return $this->tables;
    }

    /** @return list<Finding> */
    public function check(string $source, string $file): array
    {
        $findings = [];
        $lines = [];

        foreach (PackageSourceScanner::writes($source, $this->tables, $this->models) as $hit) {
            if ($hit['kind'] === 'unresolved') {
                continue;
            }

            $findings[] = new Finding('table.write', $file, $hit['line'], 'a core table is written directly: '.$hit['call'].' on '.$hit['subject'].' (the module keeps its own tables; a core table changes only through the listed classes)');
            $lines[$hit['line']] = true;
        }

        foreach ($this->schemaAndReads($source) as [$rule, $line, $message]) {
            if ($rule === 'table.read' && isset($lines[$line])) {
                continue; // already reported as a write
            }

            $findings[] = new Finding($rule, $file, $line, $message);
        }

        return $findings;
    }

    /** @return list<array{0: string, 1: int, 2: string}> */
    private function schemaAndReads(string $source): array
    {
        $tokens = PackageSourceScanner::significant($source);
        $constants = PackageSourceScanner::constants($tokens);
        $set = array_flip($this->tables);
        $out = [];

        foreach ($tokens as $i => $token) {
            // Schema::create('t', …) / Schema::connection('x')->table('t', …)
            if ($token->is(T_STRING) && $token->text === 'Schema' && ($tokens[$i + 1]->text ?? '') === '::') {
                $j = $i + 2;

                if (($tokens[$j]->text ?? '') === 'connection' && ($tokens[$j + 1]->text ?? '') === '(') {
                    $close = PackageSourceScanner::matching($tokens, $j + 1);
                    $j = $close !== null && ($tokens[$close + 1]->text ?? '') === '->' ? $close + 2 : $j;
                }

                $method = $tokens[$j]->text ?? '';

                if (in_array($method, self::SCHEMA_METHODS, true) && ($tokens[$j + 1]->text ?? '') === '(') {
                    $name = PackageSourceScanner::literal($tokens, $j + 2, $constants);

                    if ($name !== null && isset($set[$name])) {
                        $out[] = ['table.schema', $token->line, 'the schema of the core table "'.$name.'" is changed with Schema::'.$method.'() (a module makes its own tables and never alters a core one)'];
                    }
                }
            }

            // DB::table('t') / $connection->table('t') on a core table
            if ($token->is(T_STRING) && $token->text === 'table' && ($tokens[$i + 1]->text ?? '') === '(' && in_array($tokens[$i - 1]->text ?? '', ['::', '->'], true)) {
                $before = $tokens[$i - 2] ?? null;
                $isDb = ($tokens[$i - 1]->text === '::' && $before?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && str_ends_with(ltrim($before->text, '\\'), 'DB')) || $tokens[$i - 1]->text === '->';
                $name = $isDb ? PackageSourceScanner::literal($tokens, $i + 2, $constants) : null;

                if ($name !== null && isset($set[$name]) && ! (($tokens[$i - 1]->text === '::') && ($before->text ?? '') === 'Schema')) {
                    $out[] = ['table.read', $token->line, 'the core table "'.$name.'" is reached directly with table(): a module reads the core through the listed classes, not through its tables (module-api.md §2, rule 4)'];
                }
            }

            // DDL in a string
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && preg_match_all('/\b(?:ALTER|DROP|CREATE|RENAME|TRUNCATE)\s+TABLE\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?`?([a-z_][a-z0-9_]*)`?/i', $token->text, $m) > 0) {
                foreach ($m[1] as $name) {
                    if (isset($set[strtolower($name)])) {
                        $out[] = ['table.schema', $token->line, 'the schema of the core table "'.strtolower($name).'" is changed by a DDL statement (a module makes its own tables and never alters a core one)'];
                    }
                }
            }
        }

        return $out;
    }

    /** @return array<string, string> class => table, for the app's own Eloquent models that name their table */
    private function appModels(string $root): array
    {
        $models = [];

        foreach (glob($root.'/app/Models/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);

            if (preg_match('/\bclass\s+(\w+)/', $source, $class) === 1 && preg_match('/protected\s+\$table\s*=\s*[\'"](\w+)[\'"]/', $source, $table) === 1) {
                $models['App\\Models\\'.$class[1]] = $table[1];
            }
        }

        return $models;
    }
}
