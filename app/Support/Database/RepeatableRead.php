<?php

namespace App\Support\Database;

use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * SEC-5b: the app's MySQL / MariaDB sessions run at READ COMMITTED (config/database.php), so every read after a lock sees the latest
 * committed data. READ COMMITTED also switches off InnoDB's GAP locks: a `SELECT ... FOR UPDATE` then locks the rows it finds and
 * nothing else, so it no longer stops another session from INSERTING a row into the range it read.
 *
 * A transaction whose correctness rests on that gap lock — CatalogDeletion (catalog-domain-design.md §3.19.5: «FOR UPDATE on a
 * missing unique key takes a gap lock», «it additionally blocks a concurrent INSERT of a new sale line») and OrderBlockService::block()
 * («one active block per (type, key)», no unique key behind it) — runs through this instead of DB::transaction():`SET TRANSACTION ISOLATION LEVEL REPEATABLE READ` applies to the NEXT transaction of the session
 * only, so the session is back at READ COMMITTED as soon as it ends. Its deciding reads are locking reads already, so the older
 * snapshot REPEATABLE READ keeps for plain reads decides nothing there.
 *
 * Inside an already open transaction the level cannot change (MySQL refuses it): the work joins that transaction as it is, as
 * DB::transaction() would — a test's RefreshDatabase transaction, for one — and so runs at READ COMMITTED, WITHOUT the gap locks.
 * Hence the rule (SEC-5b.1): whoever opens a transaction AROUND one of these calls opens it through this class too
 * (VariationAxisRestructure::apply() does); tests/Unit/Architecture/RepeatableReadCallersTest keeps every call site to it.
 * Other drivers have no such level to ask for.
 */
final class RepeatableRead
{
    use DetectsConcurrencyErrors;

    /**
     * DB::transaction()'s contract, $attempts included: a deadlock (or another concurrency error) retries the whole closure up to
     * $attempts times. Every attempt is a NEW transaction, so REPEATABLE READ is asked for again before each one.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function transaction(Closure $work, int $attempts = 1): mixed
    {
        if (DB::transactionLevel() > 0 || ! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return DB::transaction($work, $attempts);
        }

        for ($attempt = 1; ; $attempt++) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

            try {
                return DB::transaction($work);
            } catch (Throwable $e) {
                // DB::transaction() has rolled the attempt back already; retried only where it would itself have retried
                if ($attempt >= $attempts || DB::transactionLevel() > 0 || ! (new self)->causedByConcurrencyError($e)) {
                    throw $e;
                }
            }
        }
    }
}
