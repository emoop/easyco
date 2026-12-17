<?php

namespace App\Support\Scan;

use PhpToken;

/**
 * ARCH-1: the scanning code behind RawTableWriteTest and PackageBoundaryTest (one helper, next to UploadWriteScanner; the tests only pin what it finds).
 * Everything is read off PHP's tokenizer, so a comment is never a hit, and a string is a hit only where the call that takes it is (the table name of
 * `DB::table('orders')`, the SQL of `DB::statement('UPDATE orders …')`); a string that only mentions a table is not.
 *
 * Two things are read:
 *
 * 1. {@see self::tables()}, {@see self::models()}, {@see self::writes()}: the package tables (every table a migration under packages/EasyCo/ * /database/migrations creates),
 *    the Eloquent models that map them, and the DIRECT WRITES to those tables found in a source:
 *      - `table`    `DB::table('<package table>')` (or `->table('…')` on a connection) followed, in the same chain, by insert / insertOrIgnore / insertGetId / update / updateOrInsert /
 *                   upsert / delete / truncate / increment / decrement … (also through a variable the builder was put in);
 *      - `raw`      `DB::statement / update / insert / delete / unprepared / affectingStatement`, or a connection's `->statement / affectingStatement / unprepared / exec`, whose SQL names a
 *                   package table (the SQL is read from the literal, a heredoc, a constant of the file, or a variable assigned a literal in the file);
 *      - `static`   `PackageModel::create / insert / upsert / where(…)->update / delete / forceDelete / query()->update …` (a chain from the model class, or from a variable it was put in);
 *      - `instance` `$x->save() / update( / delete() / forceDelete() / increment( … ` and a relation's `$x->lines()->create(…)` where `$x` is a package model: typed (a parameter, a property, a
 *                   `@var`), made by `new` or from a static chain, a `foreach` over such a chain, or the `$this` of a class that extends a package model.
 *    What the tokenizer cannot tell is reported as `unresolved` (a dynamic table name, a SQL text in a variable it could not trace) and never as a hit.
 *
 * 2. {@see self::references()}: every class a source names (the `use` imports, fully qualified names, qualified names resolved through the imports, class-name strings) and the Laravel global
 *    helpers it calls: the input of the package boundary test.
 */
final class PackageSourceScanner
{
    /** Methods that WRITE, on a query builder, an Eloquent builder or a model. */
    public const WRITES = [
        'insert', 'insertOrIgnore', 'insertGetId', 'insertUsing', 'insertOrIgnoreUsing', 'update', 'updateFrom', 'updateOrInsert', 'upsert', 'delete', 'truncate',
        'increment', 'decrement', 'incrementEach', 'decrementEach',
        'create', 'createMany', 'forceCreate', 'firstOrCreate', 'updateOrCreate', 'createOrFirst', 'saveMany', 'destroy', 'forceDelete', 'restore',
        'save', 'push', 'touch', 'saveQuietly', 'updateQuietly', 'deleteQuietly', 'forceDeleteQuietly', 'incrementQuietly', 'decrementQuietly',
        'attach', 'detach', 'sync', 'syncWithoutDetaching', 'toggle', 'updateExistingPivot',
    ];

    /** Chain methods whose closure takes a model (or a batch of models) as its first parameter. */
    private const CLOSURE_METHODS = ['each', 'chunk', 'chunkById', 'chunkByIdDesc', 'eachById', 'map', 'filter', 'tap', 'through', 'lazy', 'lazyById', 'cursor'];

    private const RAW_STATIC = ['statement', 'update', 'insert', 'delete', 'unprepared', 'affectingStatement'];

    private const RAW_INSTANCE = ['statement', 'affectingStatement', 'unprepared', 'exec'];

    private const WRITE_SQL = '/\b(INSERT\s+(?:IGNORE\s+)?INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE(?:\s+TABLE)?)\b/i';

    /** The Laravel-only global helpers (a package that calls one depends on the framework as much as one that imports it). Generic names (`value`, `with`, `head`, `e` …) are left out. */
    private const HELPERS = [
        'now', 'today', 'config', 'app', 'resolve', 'cache', 'collect', 'request', 'response', 'view', 'route', 'url', 'asset', 'auth', 'session', 'abort', 'abort_if', 'abort_unless',
        'tap', 'optional', 'data_get', 'data_set', 'data_fill', 'class_basename', '__', 'trans', 'trans_choice', 'logger', 'rescue', 'retry', 'event', 'dispatch', 'bcrypt',
        'storage_path', 'base_path', 'app_path', 'config_path', 'database_path', 'public_path', 'resource_path', 'lang_path', 'validator', 'redirect', 'cookie', 'csrf_token',
        'throw_if', 'throw_unless', 'filled', 'blank', 'env',
    ];

    // ---- the package tables and models -------------------------------------------------------------------------------------------------

    /** @return list<string> sorted: every table a migration of a package creates (`Schema::create('x'` or `Schema::create(self::TABLE`, the constant read from the same file) */
    public static function tables(string $root): array
    {
        return self::createdTables(glob($root.'/packages/EasyCo/*/database/migrations/*.php') ?: []);
    }

    /** VAL-2e @return list<string> sorted: every table a migration of the APP itself creates (`database/migrations`), the same way */
    public static function appTables(string $root): array
    {
        return self::createdTables(glob($root.'/database/migrations/*.php') ?: []);
    }

    /** @param list<string> $files @return list<string> */
    private static function createdTables(array $files): array
    {
        $tables = [];

        foreach ($files as $file) {
            $tokens = self::significant((string) file_get_contents($file));
            $constants = self::constants($tokens);

            foreach ($tokens as $i => $token) {
                if ($token->text === 'Schema' && ($tokens[$i + 1]->text ?? '') === '::' && ($tokens[$i + 2]->text ?? '') === 'create' && ($tokens[$i + 3]->text ?? '') === '(') {
                    $name = self::literal($tokens, $i + 4, $constants);

                    if ($name !== null) {
                        $tables[$name] = true;
                    }
                }
            }
        }

        $tables = array_keys($tables);
        sort($tables);

        return $tables;
    }

    /** @return array<string, string> fully qualified class => table, for every Eloquent model of a package (`protected $table = '…'`) */
    public static function models(string $root): array
    {
        $models = [];

        foreach (glob($root.'/packages/EasyCo/*/src/Persistence/Eloquent/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);

            if (preg_match('/^namespace\s+([^;]+);/m', $source, $ns) === 1 && preg_match('/\bclass\s+(\w+)/', $source, $class) === 1 && preg_match('/protected\s+\$table\s*=\s*[\'"](\w+)[\'"]/', $source, $table) === 1) {
                $models[$ns[1].'\\'.$class[1]] = $table[1];
            }
        }

        ksort($models);

        return $models;
    }

    // ---- the files ---------------------------------------------------------------------------------------------------------------------

    /** @return array<string, string> relative path (forward slashes) => source, of every PHP file under the given directories of the root */
    public static function sources(string $root, array $directories): array
    {
        $sources = [];

        foreach ($directories as $directory) {
            foreach (glob($root.'/'.$directory, GLOB_ONLYDIR) ?: [] as $dir) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                    if ($file->getExtension() === 'php') {
                        $sources[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = (string) file_get_contents($file->getPathname());
                    }
                }
            }
        }

        ksort($sources);

        return $sources;
    }

    /** Whether a path (relative to the root) is a package's Persistence folder: the one place a package's own tables are written. */
    public static function isPersistence(string $path): bool
    {
        return preg_match('#^packages/EasyCo/[^/]+/src/Persistence/#', $path) === 1;
    }

    // ---- the direct writes -------------------------------------------------------------------------------------------------------------

    /**
     * @param  list<string>  $tables  the package tables
     * @param  array<string, string>  $models  fully qualified model class => table
     * @return list<array{line: int, kind: string, subject: string, call: string}> `kind` is table / raw / static / instance, or `unresolved` for what could not be told
     */
    public static function writes(string $source, array $tables, array $models): array
    {
        $tokens = self::significant($source);
        $file = new ScannedSource($tokens, $source);
        $tableSet = array_flip($tables);
        $hits = [];

        if ($file->extends !== null && isset($models[$file->extends])) {
            $file->tags[0]['$this'] = true; // a class that extends a package model: its own `$this->save()`
        }

        self::readModelMethods($file, $models, $tableSet);

        // ---- pass 1: which variables hold a package model or a builder on a package table ----------------------------------------------
        foreach ($tokens as $i => $token) {
            self::tagTypedVariable($file, $i, $models);
            self::tagAssignment($file, $i, $models, $tableSet);
            self::tagForeach($file, $i, $models, $tableSet);

            if ($subject = self::subjectAt($file, $i, $models, $tableSet)) {
                self::tagClosureParameters($file, $subject['chainFrom'], $i);
            }
        }

        foreach ($file->docs as [$at, $comment]) {
            if (preg_match_all('/@var\s+([\\\\\w|?]+)(?:\s+(\$\w+))?/', $comment, $matches, PREG_SET_ORDER) > 0) {
                foreach ($matches as $m) {
                    foreach (explode('|', ltrim($m[1], '?')) as $type) {
                        if (isset($models[self::qualify($type, $file)])) {
                            if (isset($m[2]) && $m[2] !== '') {
                                $file->tag($at, $m[2]);
                            } elseif (self::propertyNameAfter($tokens, $at) !== null) {
                                $file->tags[0]['$this->'.self::propertyNameAfter($tokens, $at)] = true;
                            }
                        }
                    }
                }
            }
        }

        // ---- pass 2: the writes ----------------------------------------------------------------------------------------------------------
        $seen = [];

        foreach ($tokens as $i => $token) {
            // a chain from a package model class or from DB::table('<package table>')
            if ($subject = self::subjectAt($file, $i, $models, $tableSet)) {
                foreach (self::chain($tokens, $subject['chainFrom']) as [$at, $name]) {
                    if (in_array($name, self::WRITES, true) && ! isset($seen[$at])) {
                        $seen[$at] = true;
                        $hits[] = ['line' => $tokens[$at]->line, 'kind' => $subject['kind'], 'subject' => $subject['label'], 'call' => $name];
                    }
                }

                continue;
            }

            // DB::table($notALiteral) / ->table($x) followed by a write: the table is not known
            if (($unknown = self::dynamicTableAt($file, $i)) !== null) {
                foreach (self::chain($tokens, $unknown) as [$at, $name]) {
                    if (in_array($name, self::WRITES, true) && ! isset($seen[$at])) {
                        $seen[$at] = true;
                        $hits[] = ['line' => $tokens[$at]->line, 'kind' => 'unresolved', 'subject' => 'table(<dynamic>)', 'call' => $name];
                    }
                }

                continue;
            }

            // a variable that holds a package model or a builder on a package table
            if ($token->is(T_VARIABLE) && ! self::isMemberName($tokens, $i)) {
                [$key, $from] = self::variableKey($tokens, $i);

                if ($file->isTagged($i, $key)) {
                    foreach (self::chain($tokens, $from) as [$at, $name]) {
                        if (in_array($name, self::WRITES, true) && ! isset($seen[$at])) {
                            $seen[$at] = true;
                            $hits[] = ['line' => $tokens[$at]->line, 'kind' => 'instance', 'subject' => $key, 'call' => $name];
                        }
                    }
                }

                continue;
            }

            // raw SQL
            if (($raw = self::rawSqlAt($file, $i, $tableSet)) !== null && ! isset($seen[$i])) {
                $seen[$i] = true;
                $hits[] = ['line' => $token->line, 'kind' => $raw['kind'], 'subject' => $raw['subject'], 'call' => $raw['call']];
            }
        }

        usort($hits, static fn (array $a, array $b): int => [$a['line'], $a['call']] <=> [$b['line'], $b['call']]);

        return $hits;
    }

    /**
     * The methods of the file that hand back a package model (a return type that names one), or a query builder made on a package table (a `…Builder` return type, in a body that
     * starts from `DB::table(…)` / a package model): a caller's `$this->thatMethod()->delete()` is a write on the table.
     *
     * @param  array<string, string>  $models
     */
    private static function readModelMethods(ScannedSource $file, array $models, array $tableSet): void
    {
        $t = $file->tokens;

        foreach ($t as $i => $token) {
            if (! $token->is(T_FUNCTION)) {
                continue;
            }

            $k = $i + (($t[$i + 1]->text ?? '') === '&' ? 2 : 1);

            if (! ($t[$k] ?? null)?->is(T_STRING) || ($t[$k + 1]->text ?? '') !== '(' || ($close = self::matching($t, $k + 1)) === null) {
                continue;
            }

            $returnsModel = false;
            $returnsBuilder = false;

            for ($j = $close + 1; isset($t[$j]) && ! in_array($t[$j]->text, ['{', ';'], true); $j++) {
                if ($t[$j]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                    $returnsModel = $returnsModel || isset($models[self::qualify($t[$j]->text, $file)]);
                    $returnsBuilder = $returnsBuilder || str_ends_with($t[$j]->text, 'Builder');
                }
            }

            if ($returnsModel) {
                $file->modelMethods[$t[$k]->text] = true;
            } elseif ($returnsBuilder) {
                for ($x = $j; isset($t[$x]) && $file->scopeOf[$x] === $i; $x++) {
                    if (self::subjectAt($file, $x, $models, $tableSet) !== null || self::dynamicTableAt($file, $x) !== null) {
                        $file->modelMethods[$t[$k]->text] = true;
                        break;
                    }
                }
            }
        }
    }

    /** @return array{kind: string, label: string, chainFrom: int}|null */
    private static function subjectAt(ScannedSource $file, int $i, array $models, array $tableSet): ?array
    {
        $t = $file->tokens;
        $token = $t[$i];

        if (self::isMemberName($t, $i)) {
            return null;
        }

        // PackageModel::method(
        if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC]) && ($t[$i + 1]->text ?? '') === '::' && ($t[$i + 2] ?? null)?->is(T_STRING) && ($t[$i + 3]->text ?? '') === '(') {
            $class = $token->is(T_STATIC) || in_array($token->text, ['self', 'parent'], true) ? $file->extends : self::qualify($token->text, $file);

            if ($class !== null && isset($models[$class])) {
                return ['kind' => 'static', 'label' => self::shortName($class), 'chainFrom' => $i + 1];
            }
        }

        // $this->method( / self::method( / static::method( of a method of this file that returns a package model, or a builder made on a package table
        if (in_array($token->text, ['$this', 'self', 'static', 'parent'], true) && in_array($t[$i + 1]->text ?? '', ['->', '::'], true) && ($t[$i + 2] ?? null)?->is(T_STRING)
            && ($t[$i + 3]->text ?? '') === '(' && isset($file->modelMethods[$t[$i + 2]->text])) {
            return ['kind' => 'instance', 'label' => $token->text.'->'.$t[$i + 2]->text.'()', 'chainFrom' => $i + 1];
        }

        // DB::table('<package table>') or <connection>->table('<package table>')
        $table = self::tableCallAt($file, $i);

        if ($table !== null && $table['table'] !== null && isset($tableSet[$table['table']])) {
            return ['kind' => 'table', 'label' => $table['table'], 'chainFrom' => $table['end'] + 1];
        }

        return null;
    }

    /** @return int|null the index to start a chain from, for `DB::table(<something it cannot read>)` / `->table(<…>)` */
    private static function dynamicTableAt(ScannedSource $file, int $i): ?int
    {
        $table = self::tableCallAt($file, $i);

        return $table !== null && $table['table'] === null ? $table['end'] + 1 : null;
    }

    /** @return array{table: string|null, end: int}|null `DB::table(` / `->table(` at `$i` (the `DB` / the `->`): the literal table name (null when it is not a literal) and the index of the closing parenthesis */
    private static function tableCallAt(ScannedSource $file, int $i): ?array
    {
        $t = $file->tokens;
        $isDb = self::isDb($t[$i], $file) && ($t[$i + 1]->text ?? '') === '::' && ($t[$i + 2]->text ?? '') === 'table' && ($t[$i + 3]->text ?? '') === '(';
        $isConnection = $t[$i]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && ($t[$i + 1]->text ?? '') === 'table' && ($t[$i + 2]->text ?? '') === '(';

        if (! $isDb && ! $isConnection) {
            return null;
        }

        $open = $isDb ? $i + 3 : $i + 2;
        $close = self::matching($t, $open);

        if ($close === null) {
            return null;
        }

        // the first argument only: a literal (or a constant of the file) closed by `)` or `,`
        $name = self::literal($t, $open + 1, $file->constants);
        $argEnd = $open + 1;

        if ($name !== null) {
            $argEnd = $open + (($t[$open + 1]->is(T_CONSTANT_ENCAPSED_STRING)) ? 2 : 4);

            if (! in_array($t[$argEnd]->text ?? '', [')', ','], true)) {
                $name = null;
            }
        }

        return ['table' => $name === null ? null : trim((string) preg_split('/\s+as\s+/i', $name)[0]), 'end' => $close];
    }

    /** @return array{kind: string, subject: string, call: string}|null */
    private static function rawSqlAt(ScannedSource $file, int $i, array $tableSet): ?array
    {
        $t = $file->tokens;
        $static = self::isDb($t[$i], $file) && ($t[$i + 1]->text ?? '') === '::' && in_array($t[$i + 2]->text ?? '', self::RAW_STATIC, true) && ($t[$i + 3]->text ?? '') === '(';
        $instance = $t[$i]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && in_array($t[$i + 1]->text ?? '', self::RAW_INSTANCE, true) && ($t[$i + 2]->text ?? '') === '(';

        if (! $static && ! $instance) {
            return null;
        }

        $method = $static ? $t[$i + 2]->text : $t[$i + 1]->text;
        $open = $static ? $i + 3 : $i + 2;
        $close = self::matching($t, $open);

        if ($close === null) {
            return null;
        }

        // the first argument: up to a `,` at the top level of the call
        $sql = '';
        $unknown = false;
        $depth = 0;

        for ($j = $open + 1; $j < $close; $j++) {
            $x = $t[$j];

            if (in_array($x->text, ['(', '[', '{'], true) || $x->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($x->text, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($x->text === ',' && $depth === 0) {
                break;
            }

            if ($x->is(T_CONSTANT_ENCAPSED_STRING)) {
                $sql .= ' '.substr($x->text, 1, -1);
            } elseif ($x->is(T_ENCAPSED_AND_WHITESPACE)) {
                $sql .= ' '.$x->text;
            } elseif ($x->is(T_VARIABLE) && ($t[$j - 1]->text ?? '') !== '->') {
                if (isset($file->strings[$x->text])) {
                    $sql .= ' '.$file->strings[$x->text];
                } else {
                    $unknown = true;
                }
            } elseif ($x->is(T_STRING) && ($t[$j - 1]->text ?? '') === '::' && isset($file->constants[$x->text])) {
                $sql .= ' '.$file->constants[$x->text];
            } elseif ($x->is(T_STRING) && ($t[$j - 1]->text ?? '') === '::') {
                $unknown = true;
            }
        }

        $named = [];

        foreach (array_keys($tableSet) as $table) {
            if (preg_match('/(?<![A-Za-z0-9_])'.preg_quote($table, '/').'(?![A-Za-z0-9_])/i', $sql) === 1) {
                $named[] = $table;
            }
        }

        // a connection's own `->statement(` etc. must also LOOK like a write; DB::… named by the task is enough with the table's name
        if ($named !== [] && ($static || preg_match(self::WRITE_SQL, $sql) === 1)) {
            return ['kind' => 'raw', 'subject' => implode(',', $named), 'call' => $method];
        }

        if ($named === [] && $unknown && $static && (trim($sql) === '' || preg_match(self::WRITE_SQL, $sql) === 1)) {
            return ['kind' => 'unresolved', 'subject' => 'sql(<dynamic>)', 'call' => $method];
        }

        return null;
    }

    // ---- tagging (pass 1) --------------------------------------------------------------------------------------------------------------

    /** `PackageModel $x` (a parameter, a property, a promoted constructor parameter, a closure parameter) */
    private static function tagTypedVariable(ScannedSource $file, int $i, array $models): void
    {
        $t = $file->tokens;

        if (! $t[$i]->is(T_VARIABLE) || self::isMemberName($t, $i)) {
            return;
        }

        $k = $i - 1;

        while ($k >= 0 && ($t[$k]->text === '&' || $t[$k]->is(T_ELLIPSIS))) {
            $k--;
        }

        $isModel = false;
        $isType = false;

        while ($k >= 0 && ($t[$k]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR]) || in_array($t[$k]->text, ['|', '?'], true))) {
            if ($t[$k]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $isType = true;
                $isModel = $isModel || isset($models[self::qualify($t[$k]->text, $file)]);
            }

            $k--;
        }

        if (! $isType || ! $isModel) {
            return;
        }

        $modifier = $k >= 0 && $t[$k]->is([T_PUBLIC, T_PRIVATE, T_PROTECTED, T_READONLY, T_STATIC, T_VAR]);
        $name = $t[$i]->text;

        if ($modifier) {
            $file->tags[0]['$this->'.substr($name, 1)] = true;
        }

        if ($file->scopeOf[$i] !== 0 || ! $modifier) {
            $file->tag($i, $name);
        }
    }

    /** `$x = <chain from a package model / a package-table builder / new PackageModel>`, `$x = $taggedVariable…` (also `$this->x = …`) */
    private static function tagAssignment(ScannedSource $file, int $i, array $models, array $tableSet): void
    {
        $t = $file->tokens;

        if (! $t[$i]->is(T_VARIABLE) || self::isMemberName($t, $i)) {
            return;
        }

        [$key, $from] = self::variableKey($t, $i);

        if (! in_array($t[$from]->text ?? '', ['=', '??='], true)) {
            return;
        }

        $end = self::statementEnd($t, $from + 1);

        if (self::containsSubject($file, $from + 1, $end, $models, $tableSet) || self::closureReturnsModel($file, $from + 1, $end, $models)) {
            if (str_starts_with($key, '$this->')) {
                $file->tags[0][$key] = true;
            } else {
                $file->tag($i, $key);
            }
        }
    }

    /** `$x = $this->timeboxed(fn (): ?PackageModel => …)`: a closure in the assignment that says, by its return type, what it hands back */
    private static function closureReturnsModel(ScannedSource $file, int $from, int $to, array $models): bool
    {
        $t = $file->tokens;

        for ($j = $from; $j <= $to && isset($t[$j]); $j++) {
            if ($t[$j]->text === ')' && ($t[$j + 1]->text ?? '') === ':') {
                for ($k = $j + 2; isset($t[$k]) && ($t[$k]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) || in_array($t[$k]->text, ['?', '|'], true)); $k++) {
                    if ($t[$k]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && isset($models[self::qualify($t[$k]->text, $file)])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** `foreach (<subject or tagged variable> as [$k =>] $v)` */
    private static function tagForeach(ScannedSource $file, int $i, array $models, array $tableSet): void
    {
        $t = $file->tokens;

        if (! $t[$i]->is(T_FOREACH) || ($t[$i + 1]->text ?? '') !== '(') {
            return;
        }

        $close = self::matching($t, $i + 1);
        $as = null;

        for ($j = $i + 2, $depth = 0; $close !== null && $j < $close; $j++) {
            if (in_array($t[$j]->text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($t[$j]->text, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($t[$j]->is(T_AS) && $depth === 0) {
                $as = $j;
                break;
            }
        }

        if ($as === null || ! self::containsSubject($file, $i + 2, $as - 1, $models, $tableSet)) {
            return;
        }

        for ($j = $as + 1; $j < $close; $j++) {
            if ($t[$j]->is(T_VARIABLE)) {
                $file->tag($i, $t[$j]->text);
            }
        }
    }

    /** `->each(function ($row) …)` / `->chunkById(100, function ($rows) …)` on a chain from a package model or builder: the first, untyped parameter holds a model (or a batch of them) */
    private static function tagClosureParameters(ScannedSource $file, int $chainFrom, int $subjectAt): void
    {
        $t = $file->tokens;

        foreach (self::chain($t, $chainFrom) as [$at, $name]) {
            if (! in_array($name, self::CLOSURE_METHODS, true) || ($t[$at + 1]->text ?? '') !== '(') {
                continue;
            }

            $close = self::matching($t, $at + 1);

            for ($j = $at + 2; $close !== null && $j < $close; $j++) {
                if ($t[$j]->is([T_FUNCTION, T_FN]) && ($t[$j + 1]->text ?? '') === '(' && ($t[$j + 2] ?? null)?->is(T_VARIABLE)) {
                    $file->tag($subjectAt, $t[$j + 2]->text);
                    break;
                }
            }
        }
    }

    /** Whether the tokens `$from..$to` contain a chain subject (a package model's static call, `new PackageModel`, a package-table builder) or a tagged variable at their start. */
    private static function containsSubject(ScannedSource $file, int $from, int $to, array $models, array $tableSet): bool
    {
        $t = $file->tokens;

        $depth = 0;

        for ($j = $from; $j <= $to && isset($t[$j]); $j++) {
            if (in_array($t[$j]->text, ['(', '[', '{'], true) || $t[$j]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;

                continue;
            }

            if (in_array($t[$j]->text, [')', ']', '}'], true)) {
                $depth--;

                continue;
            }

            if ($depth > 0) {
                continue; // what is inside a call or a closure is not what the variable holds
            }

            if (self::subjectAt($file, $j, $models, $tableSet) !== null) {
                return true;
            }

            if ($t[$j]->is(T_NEW) && ($t[$j + 1] ?? null)?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && isset($models[self::qualify($t[$j + 1]->text, $file)])) {
                return true;
            }

            if ($j === $from && $t[$j]->is(T_VARIABLE)) {
                [$key] = self::variableKey($t, $j);

                if ($file->isTagged($j, $key)) {
                    return true;
                }
            }
        }

        return false;
    }

    // ---- references (the boundary test) ------------------------------------------------------------------------------------------------

    /**
     * @return list<array{line: int, name: string, kind: string}> every class the source names, fully qualified without a leading backslash (`kind`: use / name / string),
     *                                                           and `helper:<name>` entries (kind `helper`) for a Laravel global helper it calls
     */
    public static function references(string $source): array
    {
        $tokens = self::significant($source);
        $file = new ScannedSource($tokens, $source);
        $refs = [];

        foreach ($file->imports as $import) {
            $refs[] = ['line' => $import['line'], 'name' => $import['name'], 'kind' => 'use'];
        }

        foreach ($tokens as $i => $token) {
            if (isset($file->importTokens[$i]) || ($tokens[$i - 1] ?? null)?->is(T_NAMESPACE)) {
                continue;
            }

            if ($token->is(T_NAME_FULLY_QUALIFIED)) {
                $refs[] = ['line' => $token->line, 'name' => ltrim($token->text, '\\'), 'kind' => 'name'];
            } elseif ($token->is(T_NAME_QUALIFIED) && ! str_starts_with($token->text, 'namespace\\')) {
                $refs[] = ['line' => $token->line, 'name' => self::qualify($token->text, $file), 'kind' => 'name'];
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/^[\'"]\\\\*([A-Za-z_]\w*(?:\\\\+[A-Za-z_]\w*)+)[\'"]$/', $token->text, $m) === 1) {
                $refs[] = ['line' => $token->line, 'name' => str_replace('\\\\', '\\', $m[1]), 'kind' => 'string'];
            } elseif ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && in_array(ltrim($token->text, '\\'), self::HELPERS, true) && ($tokens[$i + 1]->text ?? '') === '('
                && ! in_array($tokens[$i - 1]->text ?? '', ['->', '?->', '::', 'function', 'new', 'const'], true) && ! ($tokens[$i - 1] ?? null)?->is([T_FUNCTION, T_NEW, T_CONST])) {
                $refs[] = ['line' => $token->line, 'name' => 'helper:'.ltrim($token->text, '\\'), 'kind' => 'helper'];
            }
        }

        return $refs;
    }

    // ---- token plumbing ----------------------------------------------------------------------------------------------------------------

    /** @return list<PhpToken> */
    public static function significant(string $source): array
    {
        return array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $t): bool => ! $t->isIgnorable() && ! $t->is(T_INLINE_HTML)));
    }

    /** @param list<PhpToken> $t @return array<string, string> `const NAME = 'literal'` of the file */
    public static function constants(array $t): array
    {
        $constants = [];

        foreach ($t as $i => $token) {
            if ($token->is(T_CONST) && ($t[$i + 1] ?? null)?->is(T_STRING) && ($t[$i + 2]->text ?? '') === '=' && ($t[$i + 3] ?? null)?->is(T_CONSTANT_ENCAPSED_STRING)) {
                $constants[$t[$i + 1]->text] = substr($t[$i + 3]->text, 1, -1);
            }
        }

        return $constants;
    }

    /** @param list<PhpToken> $t @param array<string, string> $constants the literal that starts at `$at`: `'x'`, `self::X`, `static::X` (the constant read from the file) */
    public static function literal(array $t, int $at, array $constants): ?string
    {
        if (($t[$at] ?? null)?->is(T_CONSTANT_ENCAPSED_STRING)) {
            return substr($t[$at]->text, 1, -1);
        }

        if (in_array($t[$at]->text ?? '', ['self', 'static'], true) && ($t[$at + 1]->text ?? '') === '::' && isset($t[$at + 2]) && isset($constants[$t[$at + 2]->text])) {
            return $constants[$t[$at + 2]->text];
        }

        return null;
    }

    /** @param list<PhpToken> $t the index of the bracket that closes the one at `$open` */
    public static function matching(array $t, int $open): ?int
    {
        $depth = 0;

        for ($j = $open, $n = count($t); $j < $n; $j++) {
            if (in_array($t[$j]->text, ['(', '[', '{'], true) || $t[$j]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($t[$j]->text, [')', ']', '}'], true)) {
                $depth--;

                if ($depth === 0) {
                    return $j;
                }
            }
        }

        return null;
    }

    /** @param list<PhpToken> $t the index of the `;` (or the closing bracket of an enclosing call) that ends the statement that runs from `$from` */
    private static function statementEnd(array $t, int $from): int
    {
        $depth = 0;

        for ($j = $from, $n = count($t); $j < $n; $j++) {
            if (in_array($t[$j]->text, ['(', '[', '{'], true) || $t[$j]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($t[$j]->text, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    return $j - 1;
                }

                $depth--;
            } elseif ($t[$j]->text === ';' && $depth === 0) {
                return $j - 1;
            }
        }

        return $n - 1;
    }

    /**
     * The method calls of the chain that starts at `$from` (the `->` / `::` after the subject): every `->name(` / `::name(` at the top level, up to the end of the statement, the
     * closing bracket of the enclosing call or a `,`. What is inside a call's own parentheses (a closure, an argument) belongs to its own subjects.
     *
     * @param list<PhpToken> $t @return list<array{0: int, 1: string}> index of the method name, name
     */
    private static function chain(array $t, int $from): array
    {
        $calls = [];
        $depth = 0;

        for ($j = $from, $n = count($t); $j < $n; $j++) {
            $x = $t[$j];

            if (in_array($x->text, ['(', '[', '{'], true) || $x->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;

                continue;
            }

            if (in_array($x->text, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }

                $depth--;

                continue;
            }

            if ($depth > 0) {
                continue;
            }

            if ($x->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON])) {
                if (($t[$j + 1] ?? null)?->is(T_STRING) && ($t[$j + 2]->text ?? '') === '(') {
                    $calls[] = [$j + 1, $t[$j + 1]->text];
                }

                continue;
            }

            if ($x->is([T_STRING, T_VARIABLE])) {
                continue;
            }

            break;
        }

        return $calls;
    }

    /** @param list<PhpToken> $t whether the token is the name after `->` / `::` (a property or a constant, not a variable of its own) */
    private static function isMemberName(array $t, int $i): bool
    {
        return $i > 0 && in_array($t[$i - 1]->text, ['->', '?->', '::'], true);
    }

    /** @param list<PhpToken> $t @return array{0: string, 1: int} the key of the variable at `$i` (`$x`, or `$this->x`) and the index to continue a chain from */
    private static function variableKey(array $t, int $i): array
    {
        if ($t[$i]->text === '$this' && in_array($t[$i + 1]->text ?? '', ['->', '?->'], true) && ($t[$i + 2] ?? null)?->is(T_STRING) && ($t[$i + 3]->text ?? '') !== '(') {
            return ['$this->'.$t[$i + 2]->text, $i + 3];
        }

        return [$t[$i]->text, $i + 1];
    }

    /** @param list<PhpToken> $t the property declared after the docblock at `$at` (`private ?FooModel $x;`) */
    private static function propertyNameAfter(array $t, int $at): ?string
    {
        for ($j = $at; $j < $at + 6 && isset($t[$j]); $j++) {
            if ($t[$j]->is(T_VARIABLE)) {
                return substr($t[$j]->text, 1);
            }

            if (! $t[$j]->is([T_PUBLIC, T_PRIVATE, T_PROTECTED, T_READONLY, T_STATIC, T_VAR, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && ! in_array($t[$j]->text, ['?', '|'], true)) {
                return null;
            }
        }

        return null;
    }

    private static function isDb(PhpToken $token, ScannedSource $file): bool
    {
        if ($token->is(T_NAME_FULLY_QUALIFIED)) {
            return in_array(ltrim($token->text, '\\'), ['DB', 'Illuminate\\Support\\Facades\\DB'], true);
        }

        if ($token->is(T_NAME_QUALIFIED)) {
            return self::qualify($token->text, $file) === 'Illuminate\\Support\\Facades\\DB';
        }

        return $token->is(T_STRING) && (self::qualify($token->text, $file) === 'Illuminate\\Support\\Facades\\DB' || ($token->text === 'DB' && ! isset($file->uses['DB'])));
    }

    /** The fully qualified name of a name as written in this file (through its `use` imports and namespace). */
    private static function qualify(string $name, ScannedSource $file): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        $first = strstr($name, '\\', true);
        $head = $first === false ? $name : $first;

        if (isset($file->uses[$head])) {
            return $file->uses[$head].($first === false ? '' : substr($name, strlen($head)));
        }

        return ($file->namespace !== '' ? $file->namespace.'\\' : '').$name;
    }

    private static function shortName(string $class): string
    {
        $parts = explode('\\', $class);

        return end($parts);
    }
}
