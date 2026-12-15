<?php

namespace Tests\Feature\Sandbox;

use Tests\Support\EnvironmentRestore;
use Tests\Support\TestDatabase;

/**
 * Test-only plumbing for the sandbox's BOOT-TIME flag — prompt D, D1.
 *
 * WHY THIS EXISTS AT ALL: the sandbox's routes are registered once, when
 * the application boots (App\Providers\SandboxServiceProvider::boot()),
 * from config('sandbox.enabled') and app()->isProduction(). A test that
 * calls config(['sandbox.enabled' => true]) AFTER setUp() is therefore
 * always too late to prove anything about the real boot path — the routes
 * either exist already or never will. Setting the real environment
 * variable BEFORE the application is built (Laravel's Dotenv is
 * immutable, so a real process-environment value wins over .env/.env.testing)
 * is what makes these tests exercise the same code path a real deployment
 * does, rather than a hand-crafted route registration.
 *
 * THE PRODUCTION CASE NEEDS MORE THAN APP_ENV, AND THE EXTRA LINE IS
 * LOAD-BEARING: with APP_ENV=production the framework stops loading
 * .env.testing (it looks for .env.production, does not find it, and falls
 * back to .env — which points at the DEV database, the one holding the
 * real products). The database the test run was going to use is therefore
 * read out (Tests\Support\TestDatabase::configuredTestDatabase(), while .env.testing is still the file
 * in play) and pinned into DB_DATABASE before the container is built, so
 * that even a mistake in a production-environment test cannot reach
 * development data. The class that uses it
 * (SandboxRoutesProductionTest) runs no migrations and writes nothing; it
 * only READS (its requests select from site_settings and the categories),
 * so the pin is what keeps those reads off the dev database.
 *
 * THE PINNED NAME IS NEVER HARDCODED, deliberately: whatever .env.testing
 * (or a real process-level DB_DATABASE — Dotenv is immutable, so that one
 * wins) says the test database is, is what gets pinned. That is what makes
 * this class work unchanged in another worktree or after this branch is
 * merged into main, where the same file points at a differently named test
 * database. If the name cannot be determined at all, this class REFUSES to
 * guess and throws — a silent fallback to .env's dev database is exactly
 * the failure this whole mechanism exists to prevent.
 *
 * RESTORE IS MANDATORY, NOT TIDINESS: these methods mutate the PHP
 * process's own environment, which survives long after one test's
 * application is torn down and would otherwise leak into every later test
 * in the same run. Every caller restores in tearDown().
 *
 * NOT A TestCase SUBCLASS AND NOT NAMED *Test, deliberately: this is
 * infrastructure, not a test. (PHPUnit's directory suite only collects
 * *Test.php files and TestCase subclasses, so this file is loaded through
 * composer's autoload-dev mapping like any other class.)
 */
final class SandboxTestEnvironment
{
    /** @var array{putenv: array<string, string>, env: array<mixed>, server: array<mixed>}|null the whole environment as it was before the last force */
    private static ?array $savedEnvironment = null;

    /** The database name the last force pinned. */
    private static ?string $pinnedDatabase = null;

    public static function enableSandboxFlag(): void
    {
        self::set('EASYCO_SANDBOX', 'true');
    }

    public static function restoreSandboxFlag(): void
    {
        self::forget('EASYCO_SANDBOX');
    }

    public static function forceProductionEnvironment(): void
    {
        // Read BEFORE APP_ENV changes: with APP_ENV=production Laravel looks
        // for .env.production, does not find it, and falls back to .env —
        // the dev database. Capturing the intended test database first is
        // what keeps this test off it.
        $testDatabase = self::$pinnedDatabase = TestDatabase::configuredTestDatabase();

        // The environment as it is NOW, source by source, so restoreProductionEnvironment() can put back exactly that. `??=`: a
        // second force without a restore in between must not overwrite the original with the pinned value.
        self::$savedEnvironment ??= ['putenv' => getenv(), 'env' => $_ENV, 'server' => $_SERVER];

        self::set('APP_ENV', 'production');
        self::set('DB_DATABASE', $testDatabase);
        // a DB_URL of .env would override DB_DATABASE: pinned too, to the test run's own URL or to none
        self::set('DB_URL', TestDatabase::configuredTestUrl() ?? '');
    }

    /** What the last forceProductionEnvironment() pinned: the database the production application must be on. */
    public static function pinnedDatabase(): ?string
    {
        return self::$pinnedDatabase;
    }

    /**
     * APP_ENV goes back to 'testing' (the value phpunit.xml itself sets), and EVERY variable goes back to EXACTLY what it was
     * before forceProductionEnvironment() — in each of $_SERVER, $_ENV and the process environment, or "not set" for a source
     * that had none. All of them, not only DB_DATABASE: the production application loads .env, and whatever that file sets
     * (the developer's EASYCO_SANDBOX=true, mail and queue settings) stayed in the process for every later test. DB_DATABASE
     * is NOT forgotten unconditionally: a real process-level value (a private test database exported for the run) would be
     * lost for the rest of the run. Called without a preceding force, it leaves the environment alone.
     */
    public static function restoreProductionEnvironment(): void
    {
        if (self::$savedEnvironment !== null) {
            self::putBack(self::$savedEnvironment);
            self::$savedEnvironment = null;
        }

        self::set('APP_ENV', 'testing');
    }

    /**
     * TEST-WIN: only what the test CHANGED is touched in the process environment (see Tests\Support\EnvironmentRestore), and an entry
     * Windows or PHP rejects (empty name, a name with "=" or only digits, a NUL in the value) is never written back: one such entry
     * makes every later proc_open of the worker fail with «CreateProcess failed, error code: 87».
     *
     * @param  array{putenv: array<string, string>, env: array<mixed>, server: array<mixed>}  $saved
     */
    private static function putBack(array $saved): void
    {
        EnvironmentRestore::apply(EnvironmentRestore::plan($saved['putenv'], getenv()));

        $_ENV = $saved['env'];
        $_SERVER = $saved['server'];
    }

    private static function set(string $name, string $value): void
    {
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    private static function forget(string $name): void
    {
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }
}
