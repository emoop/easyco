<?php

namespace Tests\Concerns;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * SEC-5b: a race between two REAL database sessions with REAL commits, made deterministic by doing the two halves in order.
 *
 *  - Session A (the default connection) opens a transaction and makes a PLAIN read first — what the checkout's cart load, or any
 *    read before a lock, does. Under InnoDB's REPEATABLE READ that read fixes A's snapshot for every later plain read.
 *  - Session B (a second connection with the same settings) then performs the WHOLE competing operation in its own transaction
 *    and commits it. That is the moment B would have committed while A waited on B's lock.
 *  - A then performs the operation itself. Its lock is free by now; what is tested is only whether the reads that DECIDE (counts,
 *    caps, «is there already a row») see B's commit.
 *
 * WHY NO RefreshDatabase: it wraps the test in a transaction, and rows inside an uncommitted transaction are invisible to the second
 * session — the fixture must be committed. The database is put back afterwards by RestoresSchemaWithoutRemigrating (rows added since
 * setUp are deleted, the few seeded tables whose content changed are rewritten) and the test FAILS if anything is left different,
 * so a later RefreshDatabase test never inherits a row from here.
 *
 * MySQL / MariaDB only: on SQLite there is no second session, no snapshot and no row lock to race; the tests are skipped there,
 * by name.
 */
trait RacesTwoSessions
{
    use RestoresSchemaWithoutRemigrating;

    private string $otherSession = 'mysql_race_other_session';

    private ?bool $raceLeftDatabaseClean = null;

    protected function setUpRace(): void
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped("SEC-5b race tests need MySQL/MariaDB: two real sessions, real commits and InnoDB snapshots/row locks; the test database is {$driver}.");
        }

        // The suite's other classes migrate the test database; make this one safe to run alone.
        $this->artisan('migrate');
        config(['database.connections.'.$this->otherSession => config('database.connections.'.config('database.default'))]);
        $this->captureDatabaseFingerprint();
    }

    protected function tearDownRace(): void
    {
        if ($this->databaseFingerprint === []) {
            return;
        }

        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        DB::purge($this->otherSession);
        // the session's own settings (an isolation level a test forced, FOREIGN_KEY_CHECKS) go with it
        DB::purge();

        $this->restoreFingerprintedState();
        $this->raceLeftDatabaseClean = $this->databaseMatchesFingerprint();
    }

    protected function assertRaceLeftDatabaseClean(): void
    {
        if ($this->raceLeftDatabaseClean !== null) {
            static::assertTrue($this->raceLeftDatabaseClean, 'the race test left the database different from setUp(): '.implode('; ', $this->databaseFingerprintDifferences));
        }
    }

    /**
     * Session A: a transaction with its snapshot already taken by a plain read. $repeatableRead forces A's session to REPEATABLE READ
     * (MySQL's server default) first, to prove that a fix holds by its LOCKING reads alone, whatever the connection's isolation level.
     */
    protected function openSnapshotOnA(bool $repeatableRead = false): void
    {
        if ($repeatableRead) {
            DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }

        DB::beginTransaction();
        DB::table('orders')->count();
    }

    protected function isolationOfA(): string
    {
        return (string) DB::selectOne('SELECT @@transaction_isolation AS level')->level;
    }

    /**
     * Session B: $work runs on the second connection, in a transaction of its own, and is COMMITTED before this returns. Everything
     * in $work that uses the default connection (DB::, Eloquent, the repositories) goes to B for the duration.
     */
    protected function committedOnB(Closure $work): mixed
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection($this->otherSession);

        try {
            return DB::transaction($work);
        } finally {
            DB::setDefaultConnection($default);
        }
    }
}
