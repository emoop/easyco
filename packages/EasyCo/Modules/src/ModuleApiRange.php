<?php

namespace EasyCo\Modules;

use InvalidArgumentException;

/**
 * The small semver range check of the module API: `^1.0`, `~1.2`, `~1.2.3` or an exact `1.0` / `1.0.0`. Missing parts are zeros (`1.0` = 1.0.0).
 * No pre-release or build tags and no operators beyond these three: the module API is a plain MAJOR.MINOR[.PATCH] number. Nothing here needs composer/semver.
 */
final class ModuleApiRange
{
    /** @return bool whether $version (MAJOR.MINOR[.PATCH]) is inside $range. @throws InvalidArgumentException for text that is not a version or a range */
    public static function satisfies(string $range, string $version): bool
    {
        $v = self::parts($version);
        $range = trim($range);

        if ($range !== '' && ($range[0] === '^' || $range[0] === '~')) {
            $given = self::given(substr($range, 1));
            $low = self::pad($given);
            $high = $range[0] === '^' ? self::caret($given) : self::tilde($given);

            return self::compare($v, $low) >= 0 && self::compare($v, $high) < 0;
        }

        return self::compare($v, self::pad(self::given($range))) === 0;
    }

    public static function isValid(string $range): bool
    {
        try {
            self::satisfies($range, '0.0.0');

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** @return list<int> the 1 to 3 numbers written */
    private static function given(string $text): array
    {
        $text = trim($text);

        if (preg_match('/^\d+(\.\d+){0,2}$/', $text) !== 1) {
            throw new InvalidArgumentException('"'.$text.'" is not a version or a version range (^1.0, ~1.2 or 1.0)');
        }

        return array_map('intval', explode('.', $text));
    }

    /** @return array{int, int, int} */
    private static function parts(string $version): array
    {
        return self::pad(self::given($version));
    }

    /** @param list<int> $given @return array{int, int, int} */
    private static function pad(array $given): array
    {
        return [$given[0], $given[1] ?? 0, $given[2] ?? 0];
    }

    /** ^: the leftmost non-zero written part may not change (all zeros: the last written part). @param list<int> $given @return array{int, int, int} */
    private static function caret(array $given): array
    {
        $count = count($given);

        foreach ($given as $i => $n) {
            if ($n !== 0) {
                return self::bump($given, $i);
            }
        }

        return self::bump($given, $count - 1);
    }

    /** ~: one written part fewer than given may change (`~1.2` → <2.0.0; `~1.2.3` → <1.3.0; `~1` → <2.0.0). @param list<int> $given @return array{int, int, int} */
    private static function tilde(array $given): array
    {
        return self::bump($given, count($given) >= 3 ? 1 : 0);
    }

    /** @param list<int> $given @return array{int, int, int} */
    private static function bump(array $given, int $index): array
    {
        $high = self::pad($given);
        $high[$index]++;
        for ($i = $index + 1; $i < 3; $i++) {
            $high[$i] = 0;
        }

        return $high;
    }

    /** @param array{int, int, int} $a @param array{int, int, int} $b */
    private static function compare(array $a, array $b): int
    {
        return $a <=> $b;
    }
}
