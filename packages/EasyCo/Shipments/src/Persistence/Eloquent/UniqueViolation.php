<?php

namespace EasyCo\Shipments\Persistence\Eloquent;

use Illuminate\Database\QueryException;
use Throwable;

/**
 * THE ONE reader of a unique-key collision (CLAUDE.md rule 3): SQLSTATE 23000 + the driver's own code through QueryException::$errorInfo
 * (MySQL / MariaDB 1062, SQLite 19), never the message text. The later ShipmentService reuses it.
 *
 * It says "a unique key refused this", not which one: the caller that needs to know asks the database (is there a live shipment for the order?).
 * SQLite's code 19 is also given for a NOT NULL, FK or CHECK failure (PDO shows no extended code), so a caller that can hit those on SQLite
 * must not read code 19 as proof of a duplicate; on MySQL the code is exact (a CHECK failure is 3819, an FK failure 1452).
 */
final class UniqueViolation
{
    public const SQLSTATE_INTEGRITY = '23000';

    /** @var list<int> */
    public const DRIVER_CODES = [1062, 19];

    public static function is(Throwable $e): bool
    {
        if (! $e instanceof QueryException) {
            return false;
        }

        $info = $e->errorInfo ?? [];

        return ($info[0] ?? null) === self::SQLSTATE_INTEGRITY && in_array((int) ($info[1] ?? 0), self::DRIVER_CODES, true);
    }
}
