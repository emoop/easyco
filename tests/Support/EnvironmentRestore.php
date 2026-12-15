<?php

namespace Tests\Support;

/**
 * TEST-WIN: how a test gives the process environment back. Pure logic (arrays in, a plan out) plus one function that applies the plan
 * with putenv(), so every rule is asserted on every OS without touching the real environment.
 *
 * WHY IT HAS RULES: on Windows a child process (`proc_open`, `exec`) is started with the parent's environment block, and CreateProcess
 * refuses a block it does not like with «error code: 87». Measured on PHP 8.3 / Windows 10: an entry with an EMPTY name, an entry whose
 * NAME IS ONLY DIGITS (PHP turns it into an integer array key, which it then cannot write into the block) and a value with a NUL byte each
 * make EVERY later proc_open of the same process fail, long after the test that put it there (ModuleInstallerTest::setUp starts `composer`).
 * `=C:`-style names are NOT such a case here: getenv() never returns them, and a block that has them starts a child without a problem.
 * A test must therefore touch only what it changed, and must never re-create an entry Windows or PHP will reject.
 *
 *  - plan():     what has to be done to go from the CURRENT environment back to the SAVED one: names to remove (set now, not saved) and
 *                values to put back (saved, now missing or different). An unchanged name is never in the plan. A name with "=" in it, and an entry
 *                that rejected() lists, is never in the plan, in either direction.
 *  - rejected(): the entries of an environment a child process cannot be started with (the three measured above), as «NAME: why» lines.
 *  - apply():    runs a plan.
 */
final class EnvironmentRestore
{
    /**
     * @param  array<array-key, mixed>  $saved  the environment as it was (getenv())
     * @param  array<array-key, mixed>  $current  the environment as it is now (getenv())
     * @param  bool|null  $windows  null: the OS this runs on (a digits-only name is refused on Windows only)
     * @return array{unset: list<string>, put: array<string, string>}
     */
    public static function plan(array $saved, array $current, ?bool $windows = null): array
    {
        $windows ??= PHP_OS_FAMILY === 'Windows';
        $plan = ['unset' => [], 'put' => []];

        foreach ($current as $name => $value) {
            $name = (string) $name;

            if (! array_key_exists($name, $saved) && self::usable($name, $value, $windows)) {
                $plan['unset'][] = $name;
            }
        }

        foreach ($saved as $name => $value) {
            $name = (string) $name;

            if (self::usable($name, $value, $windows) && (! array_key_exists($name, $current) || (string) $current[$name] !== (string) $value)) {
                $plan['put'][$name] = (string) $value;
            }
        }

        return $plan;
    }

    /**
     * @param  array<array-key, mixed>  $environment
     * @return list<string> «NAME: reason» for every entry a child process cannot be started with
     */
    public static function rejected(array $environment, ?bool $windows = null): array
    {
        $windows ??= PHP_OS_FAMILY === 'Windows';
        $found = [];

        foreach ($environment as $name => $value) {
            $reason = self::why((string) $name, $value, $windows, is_int($name));

            if ($reason !== null) {
                $found[] = ($name === '' ? '(empty name)' : $name).': '.$reason;
            }
        }

        return $found;
    }

    /** @param array{unset: list<string>, put: array<string, string>} $plan */
    public static function apply(array $plan): void
    {
        foreach ($plan['unset'] as $name) {
            putenv($name);
        }

        foreach ($plan['put'] as $name => $value) {
            putenv($name.'='.$value);
        }
    }

    /** A name this class will touch at all: putenv() can write it and CreateProcess accepts it. */
    private static function usable(string $name, mixed $value, bool $windows): bool
    {
        // putenv() cannot write a name with "=" at all (it would split it); getenv() never lists the `=C:` entries, so none of them is ever in a plan
        return ! str_contains($name, '=') && self::why($name, $value, $windows, false) === null;
    }

    private static function why(string $name, mixed $value, bool $windows, bool $integerKey): ?string
    {
        if ($name === '') {
            return 'empty name';
        }

        if (str_contains($name, "\0")) {
            return 'name has a NUL byte';
        }

        if (is_string($value) && str_contains($value, "\0")) {
            return 'value has a NUL byte';
        }

        if ($windows && ($integerKey || ctype_digit($name))) {
            return 'name is only digits';
        }

        return null;
    }
}
