<?php

namespace App\Modules\Check;

/**
 * VAL-2e: the list of `packages/EasyCo/documents/module-api.md` (the ```module-api block), read for `easyco:check-module`.
 *
 * One line is `Class` (the class), `Class::member` (a method, a constant, an enum case or a public property). Lines starting with `#` are comments.
 *
 * What a line promises (module-api.md §4):
 *   - `Class`          the class itself (to name, type-hint, catch, `new`), its public constructor, its public properties and, for an enum, its cases;
 *   - `Class::member`  that member, and only that one: any other method or constant of the class is private to the core, however public it is.
 * {@see self::covers()} is the one place that says it; the check and the document's own test read the list through it.
 */
final class ModuleApiList
{
    /** @var array<string, true> lower-case class => a line `Class` exists */
    private array $bare = [];

    /** @var array<string, array<string, true>> lower-case class => lower-case member => true */
    private array $members = [];

    /** @var array<string, string> lower-case class => the class as written */
    private array $names = [];

    /** @param list<string> $lines */
    public function __construct(array $lines)
    {
        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || $line[0] === '#') {
                continue;
            }

            [$class, $member] = array_pad(explode('::', $line, 2), 2, null);
            $key = strtolower($class);
            $this->names[$key] = $class;

            if ($member === null) {
                $this->bare[$key] = true;
            } else {
                $this->members[$key][strtolower($member)] = true;
            }
        }
    }

    public static function fromDocument(string $markdown): self
    {
        preg_match('/```module-api\R(.*?)```/s', $markdown, $m);

        return new self(preg_split('/\R/', $m[1] ?? '') ?: []);
    }

    public static function read(?string $path = null): self
    {
        return self::fromDocument((string) file_get_contents($path ?? base_path('packages/EasyCo/documents/module-api.md')));
    }

    /** The class has a line of its own, or a member line (a class that only lists members is still a class a module may name). */
    public function hasClass(string $class): bool
    {
        $key = strtolower(ltrim($class, '\\'));

        return isset($this->bare[$key]) || isset($this->members[$key]);
    }

    /** `Class` is listed as a whole (its line is there): §4's promise of the constructor, the properties and the cases applies. */
    public function hasBareLine(string $class): bool
    {
        return isset($this->bare[strtolower(ltrim($class, '\\'))]);
    }

    public function hasMember(string $class, string $member): bool
    {
        return isset($this->members[strtolower(ltrim($class, '\\'))][strtolower($member)]);
    }

    /**
     * Whether a member of a class is something a module may use: its own line, or §4's promise of a listed class (constructor, public property, enum case).
     *
     * @param  string  $kind  `method`, `property` or `constant` (a constant or an enum case)
     */
    public function covers(string $class, string $member, string $kind, bool $isEnumCase = false): bool
    {
        if ($this->hasMember($class, $member)) {
            return true;
        }

        if (! $this->hasBareLine($class)) {
            return false;
        }

        return match ($kind) {
            'property' => true,
            'constant' => $isEnumCase,
            'method' => strtolower($member) === '__construct',
            default => false,
        };
    }

    /** @return list<string> the listed classes that have a line `Class::$member` (the receiver of `$x->member` when the type of `$x` is not known) */
    public function classesWithMember(string $member): array
    {
        $found = [];

        foreach ($this->members as $class => $members) {
            if (isset($members[strtolower($member)])) {
                $found[] = $this->names[$class];
            }
        }

        return $found;
    }

    /** @return list<string> */
    public function classes(): array
    {
        return array_values($this->names);
    }
}
