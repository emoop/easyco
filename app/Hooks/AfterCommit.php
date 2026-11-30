<?php

namespace App\Hooks;

use EasyCo\Extensibility\Hook;
use Illuminate\Support\Facades\DB;

/**
 * Fires an ACTION hook once the OUTERMOST database transaction has committed (courier-integration-design.md §15.13.3 R2).
 *
 * With no transaction open (every production caller today) the hook fires at once, exactly as a direct Hook::fire() would.
 * Inside an outer transaction (a test, a future caller) it waits for that transaction and is DROPPED if it rolls back, so a
 * listener is never told about a fact the database does not hold. Order of firing is the order of registration.
 */
final class AfterCommit
{
    public static function fire(string $name, mixed ...$args): void
    {
        DB::afterCommit(static function () use ($name, $args): void {
            Hook::fire($name, ...$args);
        });
    }
}
