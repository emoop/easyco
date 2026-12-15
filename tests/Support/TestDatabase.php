<?php

namespace Tests\Support;

use Dotenv\Dotenv;
use RuntimeException;

/**
 * PERF-T1.1: the ONE answer to "which database is the test database", and the fail-closed check that it is safe to run
 * the tests against it. Read by ProcessIsolation (tests/bootstrap.php, every run) and by the production-environment
 * sandbox tests (tests/Feature/Sandbox/SandboxTestEnvironment). Plain PHP: it is used before any application is booted.
 */
final class TestDatabase
{
    /**
     * The env file a PHPUnit run loads — Laravel picks it because
     * phpunit.xml puts APP_ENV=testing into the process environment (see
     * Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables).
     */
    private const TEST_ENVIRONMENT_FILE = '.env.testing';

    /**
     * The database this test run was configured to use — i.e. the value
     * DB_DATABASE would have had if APP_ENV had stayed 'testing'.
     *
     * Read from the environment, never from config()/app(): this runs
     * before the container is built, so there is no config repository to
     * ask yet — and asking one would be circular, since this is what
     * decides what the application gets built with.
     *
     * SOURCE ORDER, matching what Laravel itself would do:
     * 1. a real process-environment DB_DATABASE (phpunit.xml's <env> block,
     *    a CI variable, an exported shell value) — Env's repository is
     *    immutable, so a process value beats any file;
     * 2. .env.testing — the file Laravel loads when APP_ENV=testing, i.e.
     *    what every other test in this suite runs against.
     * Parsed with Dotenv::parse(), the same parser Laravel uses, rather than
     * a hand-rolled regex over the file.
     *
     * .env IS DELIBERATELY NOT A SOURCE, and its absence from the list above
     * is the point of this method rather than an oversight: .env is the file
     * Laravel falls back to precisely when .env.testing is absent — i.e. the
     * dev-database case the pin exists to make impossible. Reading it here
     * would reinstate the failure mode the pin prevents: a
     * production-environment test quietly pointed at the database holding the
     * real products.
     *
     * $envTestingPath exists so the rule above can be TESTED without touching
     * any real env file: a test writes its own .env.testing (plus a tempting
     * sibling .env the method must ignore) into a temp directory and passes
     * the path — see SandboxTestEnvironmentTest, including the throwing case.
     *
     * Throws when neither source names a database: refusing to guess is the
     * only safe option here, because an unpinned run falls back to .env — the
     * dev database.
     */
    public static function configuredTestDatabase(?string $envTestingPath = null): string
    {
        $fromProcess = self::fromProcessEnvironment('DB_DATABASE');

        if ($fromProcess !== null) {
            return $fromProcess;
        }

        // base_path() is not usable yet — no application has been booted at this point.
        $path = $envTestingPath ?? \dirname(__DIR__, 2).DIRECTORY_SEPARATOR.self::TEST_ENVIRONMENT_FILE;

        $value = self::fromFile($path, 'DB_DATABASE');

        if ($value !== null) {
            return $value;
        }

        throw new RuntimeException(
            'Refusing to run the tests: the test database name is empty. DB_DATABASE is absent from the process '.
            "environment, and {$path} declares none. Refusing to fall back to whatever .env points at (the dev database)."
        );
    }

    /** DB_DATABASE of .env, parsed and NOT loaded: nothing of that file reaches the process. Null without a file or a value. */
    public static function developmentDatabase(string $envPath): ?string
    {
        return self::fromFile($envPath, 'DB_DATABASE');
    }

    /**
     * DB_URL of the test run, or null when none is set: the process environment first, then .env.testing (the same order
     * as configuredTestDatabase()). Laravel lets a URL override DB_DATABASE (config/database.php, 'url' => env('DB_URL')),
     * so a set URL is the database the tests would really use.
     */
    public static function configuredTestUrl(?string $envTestingPath = null): ?string
    {
        $fromProcess = self::fromProcessEnvironment('DB_URL');

        if ($fromProcess !== null) {
            return $fromProcess;
        }

        return self::fromFile($envTestingPath ?? \dirname(__DIR__, 2).DIRECTORY_SEPARATOR.self::TEST_ENVIRONMENT_FILE, 'DB_URL');
    }

    /**
     * Throws unless $testDatabase is safe to be migrated, truncated and written by tests: it has a name, the name contains
     * "test", and it is not the database .env names. Letter case is ignored: MySQL on Windows ignores it in database names.
     *
     * $testUrl is the DB_URL of the run, when one is set: it overrides the database name, so the database in its path
     * must pass the same rules. A URL that names no database, or cannot be read, is refused.
     */
    public static function assertSafe(string $testDatabase, ?string $envDatabase, ?string $testUrl = null): void
    {
        self::assertSafeName($testDatabase, $envDatabase, 'the test database');

        if ($testUrl !== null && trim($testUrl) !== '') {
            self::assertSafeName(self::databaseOfUrl($testUrl), $envDatabase, 'the database of DB_URL');
        }
    }

    /** The database a connection URL names (its path), or '' when it names none or the URL cannot be parsed. */
    private static function databaseOfUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) ? rawurldecode(trim($path, '/')) : '';
    }

    private static function assertSafeName(string $database, ?string $envDatabase, string $what): void
    {
        $reason = match (true) {
            trim($database) === '' => "{$what} name is empty.",
            stripos($database, 'test') === false => "{$what} \"{$database}\" does not contain \"test\" in its name.",
            $envDatabase !== null && strcasecmp($database, $envDatabase) === 0 => "{$what} \"{$database}\" is the database of .env (DB_DATABASE), and the tests would empty it.",
            default => null,
        };

        if ($reason !== null) {
            throw new RuntimeException('Refusing to run the tests: '.$reason.' Set DB_DATABASE (and DB_URL, if one is set) in .env.testing (or in the process environment) to a database of its own with "test" in its name.');
        }
    }

    private static function fromFile(string $path, string $name): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $value = (string) (Dotenv::parse((string) file_get_contents($path))[$name] ?? '');

        return $value === '' ? null : $value;
    }

    private static function fromProcessEnvironment(string $name): ?string
    {
        foreach ([$_SERVER, $_ENV] as $source) {
            if (isset($source[$name]) && $source[$name] !== '') {
                return (string) $source[$name];
            }
        }

        $value = getenv($name);

        return $value === false || $value === '' ? null : (string) $value;
    }
}
