<?php

namespace App\Modules\Check;

use App\Support\Scan\PackageSourceScanner;
use App\Support\Scan\ScannedSource;
use PhpToken;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;

/**
 * VAL-2e: every class of the core, and every member of one, that a module's PHP source uses, read off PHP's tokenizer (one scanner for `easyco:check-module` and the
 * tests that pin it; the class-level part is the same `PackageSourceScanner::references()` the package boundary test reads). It never loads or runs the module's code:
 * only the CORE's classes are reflected (to know the declaring class of a member and the type a call returns).
 *
 * What it follows:
 *   - `Class::member` written out (a static call, a constant, an enum case, a static property) through the file's imports;
 *   - `$x->member` / `$x?->member` where the type of `$x` is written in the source: a parameter, a promoted or declared property (`$this->x`), a `@var` / `@param`, `new Class`,
 *     `Class::method()` (the declared return type of the core's method), `app(Class::class)` / `->make(Class::class)`, a `catch (Class $e)` and an `$x instanceof Class`
 *     (taken as true for the rest of the function: flow is not tracked); and a chain of these (`$a->b()->c`), each step by the declared return or property type;
 *   - a receiver typed `object`, `mixed` or not typed at all: its type is INFERRED from the member's name and the listed API (the listed classes that list a member of that
 *     name); the uses that come out of that are marked `inferred`. A member that matches nothing is reported as `unresolved`, never as a hit.
 *
 * LIMITS: a name built from pieces, a call through a variable function, `__call` / `__get` magic, a value passed through the module's own helper that returns a core type (its
 * own file is scanned, its call site is not followed), and a template (`.blade.php`) are not seen. Type the receiver (a parameter type, a `@var`) to make a use certain.
 */
final class CoreUseScanner
{
    private const BUILTIN = [
        'self', 'static', 'parent', 'int', 'float', 'string', 'bool', 'array', 'callable', 'iterable', 'void', 'never', 'null', 'false', 'true', 'object', 'mixed', 'closure',
    ];

    private const CONTAINER_CALLS = ['app', 'resolve', 'make', 'makeWith', 'get'];

    /** @var list<PhpToken> */
    private array $t = [];

    private ScannedSource $file;

    /** @var array<int, array<string, array<string, true>>> scope => variable key => the core classes it holds */
    private array $env = [];

    /** @var array<int, array<string, true>> scope => variable key => the value may be anything (an `object`, a `mixed`, no type) */
    private array $open = [];

    /** @var list<CoreUse> */
    private array $uses = [];

    /** @var list<array{line: int, member: string}> */
    private array $unresolved = [];

    public function __construct(private readonly ModuleApiList $api) {}

    /** @return array{uses: list<CoreUse>, unresolved: list<array{line: int, member: string}>} */
    public function scan(string $source): array
    {
        $this->t = PackageSourceScanner::significant($source);
        $this->file = new ScannedSource($this->t, $source);
        $this->env = [];
        $this->open = [];
        $this->uses = [];
        $this->unresolved = [];

        $this->classNames($source);
        $this->declarations();
        $this->walk();

        usort($this->uses, static fn (CoreUse $a, CoreUse $b): int => [$a->line, $a->class, (string) $a->member] <=> [$b->line, $b->class, (string) $b->member]);

        return ['uses' => $this->uses, 'unresolved' => $this->unresolved];
    }

    public static function isCore(string $class): bool
    {
        return str_starts_with($class, 'App\\') || str_starts_with($class, 'EasyCo\\');
    }

    // ---- the classes the source names ----------------------------------------------------------------------------------------------------

    private function classNames(string $source): void
    {
        $seen = [];

        foreach (PackageSourceScanner::references($source) as $reference) {
            $name = $reference['name'];

            if ($reference['kind'] === 'helper' || ! self::isCore($name) || isset($seen[$name.'|'.$reference['line']])) {
                continue;
            }
            $seen[$name.'|'.$reference['line']] = true;

            if ($this->isNamespaceOnly($name)) {
                continue;
            }

            $this->uses[] = new CoreUse($name, null, 'class', $reference['line'], false, $this->api->hasClass($name));
        }
    }

    /** `use EasyCo\Shipping\Carrier;` imports a namespace, not a class: it names no class of its own. */
    private function isNamespaceOnly(string $name): bool
    {
        if (class_exists($name) || interface_exists($name) || enum_exists($name) || trait_exists($name)) {
            return false;
        }

        foreach ($this->api->classes() as $listed) {
            if (str_starts_with(strtolower($listed), strtolower($name).'\\')) {
                return true;
            }
        }

        return false;
    }

    // ---- what the source says about its variables -------------------------------------------------------------------------------------

    private function declarations(): void
    {
        $t = $this->t;

        foreach ($t as $i => $token) {
            if ($token->is([T_FUNCTION, T_FN])) {
                $this->functionParameters($i);
            } elseif ($token->is(T_VARIABLE) && ($this->file->scopeOf[$i] ?? 0) === 0 && $token->text !== '$this') {
                $this->propertyDeclaration($i);
            }
        }

        foreach ($this->file->docs as [$index, $text]) {
            $this->docblock($index, $text);
        }
    }

    private function functionParameters(int $i): void
    {
        $t = $this->t;
        $k = $i + 1;

        if (($t[$k]->text ?? '') === '&') {
            $k++;
        }

        if (($t[$k] ?? null)?->is(T_STRING) && ($t[$k + 1]->text ?? '') === '(') {
            // a named function: its parameters belong to its own scope, and only when it has a body
            if (($this->file->scopeOf[$i] ?? 0) !== $i) {
                return;
            }

            $open = $k + 1;
            $scope = $i;
        } elseif (($t[$k]->text ?? '') === '(') {
            $open = $k;
            $scope = $this->file->scopeOf[$i] ?? 0;
        } else {
            return;
        }

        $close = $this->match($open);

        if ($close === null) {
            return;
        }

        $start = $open + 1;
        $depth = 0;

        for ($j = $start; $j <= $close; $j++) {
            $text = $t[$j]->text;

            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true) && $j < $close) {
                $depth--;
            }

            if ($j === $close || ($depth === 0 && $text === ',')) {
                $this->parameter($start, $j - 1, $scope);
                $start = $j + 1;
            }
        }
    }

    private function parameter(int $from, int $to, int $scope): void
    {
        $t = $this->t;
        $promoted = false;
        $classes = [];
        $open = true;
        $typed = false;

        for ($j = $from; $j <= $to; $j++) {
            $token = $t[$j];

            if ($token->is([T_PUBLIC, T_PRIVATE, T_PROTECTED])) {
                $promoted = true;
            } elseif ($token->is(T_VARIABLE)) {
                $this->record($promoted ? 0 : $scope, $promoted ? '$this->'.substr($token->text, 1) : $token->text, $classes, $typed && ! $open);

                return;
            } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $lower = strtolower($token->text);

                if (in_array($lower, ['object', 'mixed'], true)) {
                    $typed = true;
                    $open = true;
                    $classes = [];

                    continue;
                }

                $typed = true;
                $open = false;
                $name = $this->nameAt($j);

                if ($name !== null && self::isCore($name)) {
                    $classes[] = $name;
                }
            }
        }
    }

    /** @param list<string> $classes */
    private function record(int $scope, string $key, array $classes, bool $known): void
    {
        foreach ($classes as $class) {
            $this->env[$scope][$key][$class] = true;
        }

        if (! $known && $classes === []) {
            $this->open[$scope][$key] = true;
        }
    }

    /** A property of a class: modifiers, an optional type, the variable. */
    private function propertyDeclaration(int $i): void
    {
        $t = $this->t;
        $j = $i - 1;
        $classes = [];
        $typed = false;
        $open = true;

        while ($j >= 0 && ($t[$j]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) || in_array($t[$j]->text, ['?', '|', '&'], true))) {
            if ($t[$j]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $typed = true;
                $lower = strtolower($t[$j]->text);

                if (! in_array($lower, ['object', 'mixed'], true)) {
                    $open = false;
                    $name = $this->nameAt($j);

                    if ($name !== null && self::isCore($name)) {
                        $classes[] = $name;
                    }
                }
            }
            $j--;
        }

        $modifiers = false;

        while ($j >= 0 && $t[$j]->is([T_PUBLIC, T_PRIVATE, T_PROTECTED, T_STATIC, T_READONLY, T_VAR, T_FINAL, T_ABSTRACT])) {
            $modifiers = true;
            $j--;
        }

        if (! $modifiers || in_array($t[$j]->text ?? '', ['(', ','], true)) {
            return;
        }

        $this->record(0, '$this->'.substr($t[$i]->text, 1), $classes, $typed && ! $open);
    }

    private function docblock(int $index, string $text): void
    {
        if (preg_match_all('/@(var|param)\s+(\S+)(?:\s+(\$\w+))?/', $text, $matches, PREG_SET_ORDER) < 1) {
            return;
        }

        $t = $this->t;

        foreach ($matches as $m) {
            $classes = $this->docClasses($m[2]);

            if ($classes === []) {
                continue;
            }

            if ($m[1] === 'param') {
                $scope = null;

                for ($j = $index; $j < min($index + 14, count($t)); $j++) {
                    if ($t[$j]->is([T_FUNCTION, T_FN])) {
                        $scope = ($this->file->scopeOf[$j] ?? 0) === $j ? $j : ($this->file->scopeOf[$j] ?? 0);

                        break;
                    }
                }

                if ($scope !== null && isset($m[3])) {
                    $this->record($scope, $m[3], $classes, true);
                }

                continue;
            }

            $scope = $this->file->scopeOf[$index] ?? 0;
            $name = $m[3] ?? null;

            if ($name === null) {
                for ($j = $index; $j < min($index + 10, count($t)); $j++) {
                    if ($t[$j]->is(T_VARIABLE)) {
                        $name = $t[$j]->text;

                        break;
                    }
                }
            }

            if ($name !== null) {
                $this->record($scope === 0 ? 0 : $scope, $scope === 0 ? '$this->'.substr($name, 1) : $name, $classes, true);
            }
        }
    }

    /** @return list<string> the core classes a docblock type names (`Foo`, `?Foo`, `Foo|Bar`; a generic or an array shape is left alone) */
    private function docClasses(string $type): array
    {
        $out = [];

        foreach (explode('|', $type) as $part) {
            $part = ltrim($part, '?');
            $absolute = str_starts_with($part, '\\');
            $part = ltrim($part, '\\');

            if ($part === '' || preg_match('/^[\\\\\w]+$/', $part) !== 1 || in_array(strtolower($part), self::BUILTIN, true)) {
                continue;
            }

            $name = $absolute ? $part : ltrim($this->file->qualifyName($part), '\\');

            if (self::isCore($name)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    // ---- the walk: assignments, narrowing, member uses --------------------------------------------------------------------------------

    private function walk(): void
    {
        $t = $this->t;

        foreach ($t as $i => $token) {
            $scope = $this->file->scopeOf[$i] ?? 0;

            if ($token->is(T_CATCH)) {
                $this->catchClause($i, $scope);
            } elseif ($token->is(T_INSTANCEOF)) {
                $this->narrow($i, $scope);
            } elseif ($token->is(T_VARIABLE) && ($t[$i + 1]->text ?? '') === '=' && ! in_array($t[$i - 1]->text ?? '', ['->', '?->', '::'], true)) {
                $this->assignment($i, $scope);
            } elseif ($token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && ($t[$i + 1] ?? null)?->is(T_STRING)) {
                $this->instanceMember($i, $scope);
            } elseif ($token->is(T_DOUBLE_COLON)) {
                $this->staticMember($i);
            }
        }
    }

    private function catchClause(int $i, int $scope): void
    {
        $t = $this->t;

        if (($t[$i + 1]->text ?? '') !== '(') {
            return;
        }

        $close = $this->match($i + 1);
        $classes = [];
        $variable = null;

        for ($j = $i + 2; $j < ($close ?? $i + 2); $j++) {
            if ($t[$j]->is(T_VARIABLE)) {
                $variable = $t[$j]->text;
            } elseif ($t[$j]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $name = $this->nameAt($j);

                if ($name !== null && self::isCore($name)) {
                    $classes[] = $name;
                }
            }
        }

        if ($variable !== null) {
            $this->record($scope, $variable, $classes, true);
        }
    }

    private function narrow(int $i, int $scope): void
    {
        $t = $this->t;
        $name = $this->nameAt($i + 1);

        if ($name === null || ! self::isCore($name)) {
            return;
        }

        $before = $t[$i - 1] ?? null;

        if ($before?->is(T_VARIABLE) && ! in_array($t[$i - 2]->text ?? '', ['->', '?->', '::'], true)) {
            $this->record($scope, $before->text, [$name], true);
        } elseif ($before?->is(T_STRING) && in_array($t[$i - 2]->text ?? '', ['->', '?->'], true) && ($t[$i - 3]->text ?? '') === '$this') {
            $this->record(0, '$this->'.$before->text, [$name], true);
        }
    }

    private function assignment(int $i, int $scope): void
    {
        $end = $this->chainEnd($i + 2);

        if ($end === null || ($this->t[$end + 1]->text ?? '') !== ';') {
            return;
        }

        $type = $this->typeEndingAt($end, $scope);

        if ($type['types'] !== []) {
            $this->record($scope, $this->t[$i]->text, $type['types'], true);
        }
    }

    private function instanceMember(int $i, int $scope): void
    {
        $t = $this->t;
        $name = $t[$i + 1]->text;
        $isCall = ($t[$i + 2]->text ?? '') === '(';
        $receiver = $this->typeEndingAt($i - 1, $scope);

        if ($receiver['types'] !== []) {
            foreach ($receiver['types'] as $class) {
                $this->member($class, $name, $isCall ? 'method' : 'property', $t[$i]->line, $receiver['inferred']);
            }

            return;
        }

        if ($receiver['open'] && $this->api->classesWithMember($name) === []) {
            $this->unresolved[] = ['line' => $t[$i]->line, 'member' => $name];
        }
    }

    private function staticMember(int $i): void
    {
        $t = $this->t;

        if (in_array($t[$i - 2]->text ?? '', ['->', '?->'], true)) {
            return;
        }

        $class = $this->nameAt($i - 1);
        $next = $t[$i + 1] ?? null;

        if ($class === null || ! self::isCore($class) || $next === null) {
            return;
        }

        if ($next->is(T_VARIABLE)) {
            $this->member($class, substr($next->text, 1), 'property', $next->line, false);
        } elseif ($next->is(T_STRING)) {
            $this->member($class, $next->text, ($t[$i + 2]->text ?? '') === '(' ? 'method' : 'constant', $next->line, false);
        }
    }

    // ---- one member ------------------------------------------------------------------------------------------------------------------

    private function member(string $class, string $member, string $kind, int $line, bool $inferred): void
    {
        if (! self::isCore($class)) {
            return;
        }

        try {
            $reflection = new ReflectionClass($class);
        } catch (ReflectionException) {
            return; // a core class that does not exist is reported by its name
        }

        if ($reflection->isEnum() && (in_array(strtolower($member), ['cases', 'from', 'tryfrom'], true) || in_array($member, ['name', 'value'], true))) {
            return; // the language's own members of an enum
        }

        $declaring = null;
        $isCase = false;
        $public = true;

        if ($kind === 'method' && $reflection->hasMethod($member)) {
            $method = $reflection->getMethod($member);
            $declaring = $method->getDeclaringClass()->getName();
            $public = $method->isPublic();
        } elseif ($kind === 'property' && $reflection->hasProperty($member)) {
            $property = $reflection->getProperty($member);
            $declaring = $property->getDeclaringClass()->getName();
            $public = $property->isPublic();
        } elseif ($kind === 'constant' && $reflection->hasConstant($member)) {
            $constant = $reflection->getReflectionConstant($member);
            $declaring = $constant->getDeclaringClass()->getName();
            $isCase = $constant->isEnumCase();
            $public = $constant->isPublic();
        } elseif ($kind === 'constant' && $reflection->hasMethod($member)) {
            return;
        }

        if ($declaring !== null && ! self::isCore($declaring)) {
            return; // PHP's own (Exception::getMessage, ...) or a vendor's: not the core's API
        }

        // a member the class does not have is promised by nobody (not even by §4's «public properties»)
        // (a member that is not public is promised by nobody either: a line cannot make it so)
        $listed = $declaring !== null ? $public && $this->isListed($reflection, $class, $member, $kind, $declaring, $isCase) : $this->api->hasMember($class, $member);

        $this->uses[] = new CoreUse($class, $member, $kind, $line, $inferred, $listed);
    }

    /**
     * @param  string  $written  the name the member was asked of: the module's own (a type, an import, `new`), or, for a value that came out of a listed call, the listed name of its class ({@see self::listedName()}).
     *                           Under `class_alias` (VAL-3: `App\Services\PhoneParse` is `EasyCo\Values\PhoneNumber`) the reflection only knows the target; the written name is what the list promised.
     */
    private function isListed(ReflectionClass $reflection, string $written, string $member, string $kind, ?string $declaring, bool $isCase): bool
    {
        $candidates = array_values(array_unique(array_filter([$written, $reflection->getName(), $declaring, ...array_values(class_parents($reflection->getName()) ?: []), ...array_values(class_implements($reflection->getName()) ?: [])])));

        foreach ($candidates as $candidate) {
            if ($this->api->covers($candidate, $member, $kind, $isCase)) {
                return true;
            }
        }

        return false;
    }

    // ---- types along a chain -----------------------------------------------------------------------------------------------------------

    /** @return array{types: list<string>, open: bool, inferred: bool} */
    private function typeEndingAt(int $i, int $scope): array
    {
        $t = $this->t;
        $token = $t[$i] ?? null;

        if ($token === null) {
            return $this->none();
        }

        if ($token->is(T_VARIABLE)) {
            if ($token->text === '$this') {
                return $this->none();
            }

            return $this->lookup($scope, $token->text);
        }

        if ($token->text === ')') {
            return $this->callEndingAt($i, $scope);
        }

        $before = $t[$i - 1] ?? null;

        if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && $before !== null) {
            if ($before->is(T_NEW)) {
                $name = $this->nameAt($i);

                return $name !== null && self::isCore($name) ? $this->of([$name]) : $this->none();
            }

            if (in_array($before->text, ['->', '?->'], true) && $token->is(T_STRING)) {
                if (($t[$i - 2]->text ?? '') === '$this') {
                    return $this->lookup(0, '$this->'.$token->text);
                }

                return $this->propertyType($this->typeEndingAt($i - 2, $scope), $token->text);
            }

            if ($before->text === '::' && $token->is(T_STRING)) {
                $class = $this->nameAt($i - 2);

                if ($class !== null && self::isCore($class) && enum_exists($class) && defined($class.'::'.$token->text)) {
                    return $this->of([$class]);
                }
            }
        }

        return $this->none();
    }

    /** @return array{types: list<string>, open: bool, inferred: bool} */
    private function callEndingAt(int $close, int $scope): array
    {
        $t = $this->t;
        $open = $this->matchBack($close);

        if ($open === null || $open === 0) {
            return $this->none();
        }

        $callee = $t[$open - 1];
        $before = $t[$open - 2] ?? null;

        if (! $callee->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
            return $this->none();
        }

        // app(Class::class), resolve(Class::class), $container->make(Class::class)
        if (in_array(strtolower($callee->text), array_map('strtolower', self::CONTAINER_CALLS), true) && ($t[$open + 2]->text ?? '') === '::' && strtolower($t[$open + 3]->text ?? '') === 'class') {
            $name = $this->nameAt($open + 1);

            if ($name !== null && self::isCore($name)) {
                return $this->of([$name]);
            }
        }

        if ($before?->is(T_NEW)) {
            $name = $this->nameAt($open - 1);

            return $name !== null && self::isCore($name) ? $this->of([$name]) : $this->none();
        }

        if ($before !== null && in_array($before->text, ['->', '?->'], true)) {
            if (($t[$open - 3]->text ?? '') === '$this') {
                return $this->none(); // a method of the module's own class
            }

            return $this->returnType($this->typeEndingAt($open - 3, $scope), $callee->text);
        }

        if ($before !== null && $before->text === '::') {
            $class = $this->nameAt($open - 3);

            return $class !== null && self::isCore($class) ? $this->returnType($this->of([$class]), $callee->text) : $this->none();
        }

        return $this->none();
    }

    /**
     * @param  array{types: list<string>, open: bool, inferred: bool}  $receiver
     * @return array{types: list<string>, open: bool, inferred: bool}
     */
    private function returnType(array $receiver, string $method): array
    {
        $types = [];
        $inferred = $receiver['inferred'];
        $classes = $receiver['types'];

        if ($classes === [] && $receiver['open']) {
            $classes = $this->api->classesWithMember($method);
            $inferred = $classes !== [];
        }

        foreach ($classes as $class) {
            try {
                $reflection = new ReflectionMethod($class, $method);
            } catch (ReflectionException) {
                continue;
            }

            array_push($types, ...$this->typeClasses($reflection->getReturnType(), $class));
        }

        $types = array_values(array_unique($types));

        return ['types' => $types, 'open' => false, 'inferred' => $inferred && $types !== []];
    }

    /**
     * @param  array{types: list<string>, open: bool, inferred: bool}  $receiver
     * @return array{types: list<string>, open: bool, inferred: bool}
     */
    private function propertyType(array $receiver, string $property): array
    {
        $types = [];

        foreach ($receiver['types'] as $class) {
            try {
                $reflection = new ReflectionProperty($class, $property);
            } catch (ReflectionException) {
                continue;
            }

            array_push($types, ...$this->typeClasses($reflection->getType(), $class));
        }

        $types = array_values(array_unique($types));

        return ['types' => $types, 'open' => false, 'inferred' => $receiver['inferred'] && $types !== []];
    }

    /** @return list<string> the core classes of a declared type (`self` and `static` are the class the member was asked of) */
    private function typeClasses(?ReflectionType $type, string $self): array
    {
        if ($type === null) {
            return [];
        }

        $named = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        $classes = [];

        foreach ($named as $one) {
            if (! $one instanceof ReflectionNamedType) {
                continue;
            }

            $name = $one->getName();

            if (in_array(strtolower($name), ['self', 'static'], true)) {
                $name = $self;
            } elseif ($one->isBuiltin()) {
                continue;
            }

            if (self::isCore($name)) {
                $classes[] = $this->listedName($name);
            }
        }

        return $classes;
    }

    /**
     * The module did not write the class of a value that a listed call returned (`PhoneNumbers::parse(…)?->e164`): it is the declared type of the core's method. When that class is
     * not listed under its own name but IS listed under an alias (`class_alias`), the use is judged under the alias, so the module is held to what the list promised and no further:
     * a module that names the target class itself (`use EasyCo\Values\PhoneNumber`) still has a class the list does not know, and fails.
     */
    private function listedName(string $class): string
    {
        if ($this->api->hasClass($class)) {
            return $class;
        }

        foreach ($this->api->classes() as $listed) {
            if (strcasecmp($listed, $class) === 0) {
                continue;
            }

            if ((class_exists($listed) || interface_exists($listed)) && strcasecmp((new ReflectionClass($listed))->getName(), $class) === 0) {
                return $listed;
            }
        }

        return $class;
    }

    // ---- small things ------------------------------------------------------------------------------------------------------------------

    /** @return array{types: list<string>, open: bool, inferred: bool} */
    private function lookup(int $scope, string $key): array
    {
        $types = array_keys(($this->env[$scope][$key] ?? []) + ($scope === 0 ? [] : []));

        return ['types' => $types, 'open' => $types === [] && isset($this->open[$scope][$key]), 'inferred' => false];
    }

    /** @param list<string> $types @return array{types: list<string>, open: bool, inferred: bool} */
    private function of(array $types): array
    {
        return ['types' => $types, 'open' => false, 'inferred' => false];
    }

    /** @return array{types: list<string>, open: bool, inferred: bool} */
    private function none(): array
    {
        return ['types' => [], 'open' => false, 'inferred' => false];
    }

    /** The fully qualified name of the name token at `$i` (null: not a name, or `self`, `static`, a builtin type). */
    private function nameAt(int $i): ?string
    {
        $token = $this->t[$i] ?? null;

        if ($token === null || ! $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) || in_array(strtolower($token->text), self::BUILTIN, true)) {
            return null;
        }

        return str_starts_with($token->text, '\\') ? ltrim($token->text, '\\') : $this->file->qualifyName($token->text);
    }

    /** The last token of the call chain that starts at `$j` (`new X(…)`, `$x`, `X::y(…)`, `f(…)`, then any `->m(…)` / `->p`), or null when it is something else. */
    private function chainEnd(int $j): ?int
    {
        $t = $this->t;
        $token = $t[$j] ?? null;

        if ($token === null) {
            return null;
        }

        if ($token->is(T_NEW)) {
            $j++;

            if (! ($t[$j] ?? null)?->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                return null;
            }

            if (($t[$j + 1]->text ?? '') === '(') {
                $j = $this->match($j + 1);
            }
        } elseif ($token->is(T_VARIABLE)) {
            // the variable itself
        } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
            if (($t[$j + 1]->text ?? '') === '::' && isset($t[$j + 2])) {
                $j += 2;

                if (($t[$j + 1]->text ?? '') === '(') {
                    $j = $this->match($j + 1);
                }
            } elseif (($t[$j + 1]->text ?? '') === '(') {
                $j = $this->match($j + 1);
            } else {
                return null;
            }
        } else {
            return null;
        }

        while ($j !== null && in_array($t[$j + 1]->text ?? '', ['->', '?->'], true) && ($t[$j + 2] ?? null)?->is(T_STRING)) {
            $j += 2;

            if (($t[$j + 1]->text ?? '') === '(') {
                $j = $this->match($j + 1);
            }
        }

        return $j;
    }

    private function match(int $open): ?int
    {
        $depth = 0;

        for ($j = $open, $n = count($this->t); $j < $n; $j++) {
            $text = $this->t[$j]->text;

            if (in_array($text, ['(', '[', '{'], true) || $this->t[$j]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;

                if ($depth === 0) {
                    return $j;
                }
            }
        }

        return null;
    }

    private function matchBack(int $close): ?int
    {
        $depth = 0;

        for ($j = $close; $j >= 0; $j--) {
            $text = $this->t[$j]->text;

            if (in_array($text, [')', ']', '}'], true)) {
                $depth++;
            } elseif (in_array($text, ['(', '[', '{'], true) || $this->t[$j]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth--;

                if ($depth === 0) {
                    return $j;
                }
            }
        }

        return null;
    }
}
